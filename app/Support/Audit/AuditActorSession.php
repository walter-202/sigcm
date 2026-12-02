<?php

declare(strict_types=1);

namespace App\Support\Audit;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Publica el actor autenticado en app.current_user_id, que es lo que leen los
 * triggers de auditoría de PostgreSQL 17 para llenar audit_events.actor_user_id.
 */
final class AuditActorSession
{
    public static function bind(int|string|null $userId, ?Connection $connection = null): void
    {
        if ($userId === null || $userId === '') {
            return;
        }

        $connection ??= DB::connection();

        if ($connection->getDriverName() !== 'pgsql') {
            return;
        }

        try {
            // En transacción el valor se limita a ella; fuera, dura la sesión.
            $connection->statement(
                "SELECT set_config('app.current_user_id', ?, ?)",
                [(string) $userId, $connection->transactionLevel() > 0]
            );
        } catch (Throwable) {
            // Una sesión restringida no debe impedir la escritura clínica por un fallo de bitácora.
        }
    }
}
