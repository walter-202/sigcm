<?php

declare(strict_types=1);

namespace App\Support\Cobros;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Destinatarios de las notificaciones operativas de cobros.
 *
 * Quién verifica un pago de una sede: el `admin_sede` de esa sede. Solo si no
 * hay ninguno (clínica sin administradores de sede) se avisa a `super_admin`,
 * para no dejar transferencias sin revisar y, a la vez, no inundar la campana
 * del superadministrador en una clínica que ya tiene administradores de sede.
 */
final class PaymentVerificationRecipients
{
    /**
     * Usuarios activos con permiso efectivo de verificación en la sede.
     *
     * @return list<User>
     */
    public static function forSite(int $siteId): array
    {
        $siteAdmins = User::query()
            ->where('is_active', true)
            ->whereHas('sites', fn (Builder $sites): Builder => $sites->whereKey($siteId))
            ->whereHas('roles', fn (Builder $roles): Builder => $roles->where('name', 'admin_sede'))
            ->get()
            ->filter(static fn (User $user): bool => $user->can('Verify:Payment'))
            ->values();

        if ($siteAdmins->isNotEmpty()) {
            /** @var list<User> $recipients */
            $recipients = $siteAdmins->all();

            return $recipients;
        }

        /** @var list<User> $fallback */
        $fallback = User::query()
            ->where('is_active', true)
            ->whereHas('roles', fn (Builder $roles): Builder => $roles->where('name', 'super_admin'))
            ->get()
            ->filter(static fn (User $user): bool => $user->can('Verify:Payment'))
            ->values()
            ->all();

        return $fallback;
    }
}
