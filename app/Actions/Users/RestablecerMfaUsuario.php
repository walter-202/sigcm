<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Models\AuditEvent;
use App\Models\User;
use App\Support\Audit\AuditActorSession;
use App\Support\Users\UserAssignmentGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Reinicia el secreto MFA y los códigos de recuperación de un usuario con motivo auditado (#18).
 */
final class RestablecerMfaUsuario
{
    /**
     * @throws AuthorizationException
     * @throws InvalidArgumentException
     */
    public function __invoke(User $target, User $actor, string $reason): void
    {
        if (! UserAssignmentGuard::isSuperAdmin($actor)) {
            throw new AuthorizationException(__('sigcm.users.errors.mfa_reset_not_allowed'));
        }

        $trimmedReason = trim($reason);

        if ($trimmedReason === '') {
            throw new InvalidArgumentException(__('sigcm.users.errors.mfa_reset_reason_required'));
        }

        if (! $target->hasAppAuthenticationEnabled()) {
            throw new InvalidArgumentException(__('sigcm.users.errors.mfa_not_enabled'));
        }

        DB::transaction(function () use ($target, $actor, $trimmedReason): void {
            AuditActorSession::bind($actor->getKey());

            $target->saveAppAuthenticationSecret(null);
            $target->saveAppAuthenticationRecoveryCodes(null);

            AuditEvent::query()->create([
                'actor_user_id' => $actor->getKey(),
                'entity_name' => 'users',
                'entity_id' => $target->getKey(),
                'operation' => 'UPDATE',
                'changed_fields' => [
                    'action' => 'mfa_reset',
                    'reason' => $trimmedReason,
                    'fields' => ['mfa_enabled'],
                    'previous' => ['mfa_enabled' => true],
                    'new' => ['mfa_enabled' => false],
                ],
                'occurred_at' => now(),
            ]);
        });
    }
}
