<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use App\Support\Users\UserAssignmentGuard;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Usuarios del panel.
 *
 * `super_admin` administra todas las cuentas. `admin_sede` administra solo las
 * cuentas que operan en su sede y **nunca las suyas**: cambiarse el rol, la sede
 * o el estado fue una escalada de privilegios en la ronda 1 de QA. Las reglas
 * viven en `UserAssignmentGuard`, que también valida el payload en las páginas.
 */
class UserPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:User') || $this->isSuperAdmin($authUser);
    }

    public function view(AuthUser $authUser, User $user): bool
    {
        return ($authUser->can('ViewAny:User') || $this->isSuperAdmin($authUser))
            && $this->canReachAccount($authUser, $user);
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:User') || $this->isSuperAdmin($authUser);
    }

    /**
     * Editar la cuenta: no la propia, no un superadmin y solo dentro de la sede
     * del actor.
     */
    public function update(AuthUser $authUser, User $user): bool
    {
        if (! ($authUser->can('Update:User') || $this->isSuperAdmin($authUser))) {
            return false;
        }

        return $this->canReachAccount($authUser, $user);
    }

    public function delete(AuthUser $authUser, User $user): bool
    {
        return false;
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return false;
    }

    /**
     * El alcance de la cuenta lo decide el guard, para que la pantalla y el
     * servidor usen exactamente la misma regla.
     */
    private function canReachAccount(AuthUser $authUser, User $user): bool
    {
        if (! $authUser instanceof User) {
            return false;
        }

        if ($this->isSuperAdmin($authUser)) {
            return true;
        }

        return UserAssignmentGuard::canManageAccount($authUser, $user);
    }

    private function isSuperAdmin(AuthUser $authUser): bool
    {
        return $authUser instanceof User && $authUser->hasRole('super_admin');
    }
}
