<?php

declare(strict_types=1);

namespace BookingSlots\Core\Services;

use BookingSlots\Core\Contracts\ConflictDetector;
use BookingSlots\Core\Data\AvailabilityQuery;
use BookingSlots\Core\Data\Slot;
use BookingSlots\Core\Exceptions\SlotNotAvailable;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Orquesta una reserva sin saber cómo se guarda: valida el slot, ejecuta el callback de la app
 * (su transacción, su modelo) y, si el almacenamiento rechaza por conflicto (otro tomó el turno),
 * lo convierte en SlotNotAvailable con sugerencias.
 *
 * Importante: $persist debe abrir y cerrar su propia transacción (p. ej. DB::transaction(...)). Así, al fallar,
 * la transacción ya está revertida y la conexión sirve para calcular sugerencias; en PostgreSQL, si se
 * reutiliza una transacción abortada, la consulta de sugerencias falla con 25P02.
 */
final class BookingGuard
{
    public function __construct(
        private readonly SlotFinder $finder,
        private readonly ConflictDetector $conflicts,
    ) {}

    /**
     * @template T
     *
     * @param  callable(Slot): T  $persist
     * @return T
     */
    public function book(AvailabilityQuery $query, CarbonImmutable $start, callable $persist, int|string|null $ignoreBookingId = null): mixed
    {
        $slot = $this->finder->assertBookable($query, $start, $ignoreBookingId);

        try {
            return $persist($slot);
        } catch (Throwable $e) {
            if ($this->conflicts->isConflict($e)) {
                throw SlotNotAvailable::withSuggestions('Otra persona tomó ese horario.', $this->finder->nextAvailable($query, ignoreBookingId: $ignoreBookingId), $query->timezone, $e);
            }

            throw $e;
        }
    }
}
