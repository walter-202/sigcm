<?php

declare(strict_types=1);

namespace App\Actions\Cobros;

use App\Models\CashSession;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use Walter\Cobros\Money;

/**
 * Abre la caja del usuario en una sede (#40, FIN-04).
 *
 * Falla si ya tiene una caja abierta en esa sede: el índice único de la base
 * también lo garantiza, esto da el mensaje en español.
 */
final class AbrirCaja
{
    public function execute(int $userId, int $siteId, Money $opening = new Money(0)): CashSession
    {
        if ($opening->isNegative()) {
            throw new InvalidArgumentException(__('caja.errors.opening_must_not_be_negative'));
        }

        $open = CashSession::openFor($userId, $siteId);

        if ($open instanceof CashSession) {
            throw new InvalidArgumentException(__('caja.errors.session_already_open'));
        }

        try {
            return CashSession::query()->create([
                'user_id' => $userId,
                'site_id' => $siteId,
                'status' => CashSession::STATUS_OPEN,
                'opened_at' => now(),
                'opening_cents' => $opening->cents,
            ]);
        } catch (QueryException $exception) {
            // Doble clic: el índice único parcial gana la carrera y se traduce
            // al mismo mensaje de negocio en vez de un 500.
            if (str_contains($exception->getMessage(), 'cash_sessions_one_open_per_user_site')) {
                throw new InvalidArgumentException(__('caja.errors.session_already_open'));
            }

            throw $exception;
        }
    }
}
