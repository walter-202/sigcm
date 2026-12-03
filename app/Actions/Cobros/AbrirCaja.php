<?php

declare(strict_types=1);

namespace App\Actions\Cobros;

use App\Models\CashSession;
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
        $open = CashSession::openFor($userId, $siteId);

        if ($open instanceof CashSession) {
            throw new InvalidArgumentException(__('caja.errors.session_already_open'));
        }

        return CashSession::query()->create([
            'user_id' => $userId,
            'site_id' => $siteId,
            'status' => CashSession::STATUS_OPEN,
            'opened_at' => now(),
            'opening_cents' => $opening->cents,
        ]);
    }
}
