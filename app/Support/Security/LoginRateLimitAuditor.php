<?php

declare(strict_types=1);

namespace App\Support\Security;

use App\Models\AuditEvent;
use App\Models\User;

/**
 * Registra bloqueos temporales de inicio de sesión en `audit_events` (#47).
 */
final class LoginRateLimitAuditor
{
    public static function record(string $email, string $ip, int $retryAfterSeconds): void
    {
        $normalizedEmail = mb_strtolower(trim($email));
        $user = $normalizedEmail !== ''
            ? User::query()->where('email', $normalizedEmail)->first(['id'])
            : null;

        AuditEvent::query()->create([
            'actor_user_id' => $user?->id,
            'entity_name' => 'users',
            'entity_id' => $user !== null ? (int) $user->id : 0,
            'operation' => 'UPDATE',
            'changed_fields' => [
                'action' => 'login_rate_limited',
                'email' => $normalizedEmail,
                'ip' => $ip,
                'retry_after_seconds' => $retryAfterSeconds,
            ],
            'occurred_at' => now(),
        ]);
    }
}
