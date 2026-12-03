<?php

declare(strict_types=1);

namespace App\Actions\Cobros;

use App\Models\CashSession;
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
        if ($session->isClosed()) {
            throw new InvalidArgumentException(__('caja.errors.session_closed'));
        }

        $totals = $session->totalsByMethod();
        $expected = $session->opening_cents + (int) ($totals['cash'] ?? 0);
        $difference = $counted->cents - $expected;

        if ($difference !== 0 && trim((string) $notes) === '') {
            throw new InvalidArgumentException(__('caja.errors.difference_reason_required'));
        }

        $session->close($counted->cents, $notes, $closedBy, $totals);

        return $session->refresh();
    }
}
