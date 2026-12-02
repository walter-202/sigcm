<?php

declare(strict_types=1);

namespace BookingSlots\Core\Services;

use BookingSlots\Core\Exceptions\InvalidSlotDuration;

/** Primera duración definida en la cadena (p. ej. servicio > recurso > valor por defecto), validada contra las permitidas. */
final class DurationResolver
{
    /**
     * @param  list<int|null>  $candidates  en orden de prioridad
     * @param  list<int>  $allowedMinutes  vacío = cualquiera
     */
    public function resolve(array $candidates, int $defaultMinutes, array $allowedMinutes = []): int
    {
        $minutes = $defaultMinutes;

        foreach ($candidates as $candidate) {
            if ($candidate !== null) {
                $minutes = $candidate;

                break;
            }
        }

        if ($allowedMinutes !== [] && ! in_array($minutes, $allowedMinutes, true)) {
            throw InvalidSlotDuration::notAllowed($minutes, $allowedMinutes);
        }

        return $minutes;
    }
}
