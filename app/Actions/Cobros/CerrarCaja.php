<?php

declare(strict_types=1);

namespace App\Actions\Cobros;

use App\Models\CashSession;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Walter\Cobros\Money;

/**
 * Cierra la caja con el conteo del cajero (#40, FIN-04).
 *
 * Congela los totales por método y calcula la diferencia. Una caja cerrada no
 * se edita: el modelo deja de aceptar cambios porque el recurso no expone la
 * edición y el cierre solo ocurre una vez.
 */
final class CerrarCaja
{
    public function execute(CashSession $session, Money $counted, ?string $notes = null, ?int $closedBy = null): CashSession
    {
        if ($counted->isNegative()) {
            throw new InvalidArgumentException(__('caja.errors.counted_must_not_be_negative'));
        }

        // Se cierra en una transacción con bloqueo: si entra un pago entre el
        // cálculo de totales y el cierre, el conteo quedaría mal.
        return DB::transaction(function () use ($session, $counted, $notes, $closedBy): CashSession {
            $locked = CashSession::query()->whereKey($session->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->isClosed()) {
                throw new InvalidArgumentException(__('caja.errors.session_closed'));
            }

            return $this->closeLocked($locked, $counted, $notes, $closedBy);
        });
    }

    private function closeLocked(CashSession $locked, Money $counted, ?string $notes, ?int $closedBy): CashSession
    {
        $totals = $locked->totalsByMethod();
        $expected = $locked->opening_cents + (int) ($totals['cash'] ?? 0);
        $difference = $counted->cents - $expected;

        if ($difference !== 0 && trim((string) $notes) === '') {
            throw new InvalidArgumentException(__('caja.errors.difference_reason_required'));
        }

        $locked->close($counted->cents, $notes, $closedBy, $totals);

        return $locked->refresh();
    }
}
