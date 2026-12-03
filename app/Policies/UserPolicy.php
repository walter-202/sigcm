<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Usuarios del panel.
 *
 * `super_admin` administra todas las cuentas. `admin_sede` administra solo las
 * cuentas que operan en alguna de sus sedes, y no puede conceder roles de
 * administración global ni tocar cuentas de fuera de su sede.
 */
class UserPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:User') || $authUser->hasRole('super_admin');
    }

    public function view(AuthUser $authUser, User $user): bool
    {
        return ($authUser->can('ViewAny:User') || $authUser->hasRole('super_admin'))
            && $this->sharesSite($authUser, $user);
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:User') || $authUser->hasRole('super_admin');
    }

    /**
     * No se edita una cuenta de otra sede ni una que sea `super_admin`, salvo
     * que quien edite también lo sea.
     */
    public function update(AuthUser $authUser, User $user): bool
    {
        if (! ($authUser->can('Update:User') || $authUser->hasRole('super_admin'))
            || ! $this->sharesSite($authUser, $user)) {
            return false;
        }

        // El actor ya pasó por `sharesSite()`, que exige ser `super_admin` o
        // compartir sede; aquí solo se impide que un administrador de sede toque
        // una cuenta con el rol global.
        return $this->isSuperAdmin($authUser)
            || ! $user->hasRole('super_admin');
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
     * `super_admin` ve todas las cuentas; un administrador de sede solo las que
     * comparten alguna de sus sedes.
     */
    private function sharesSite(AuthUser $authUser, User $user): bool
    {
        if ($this->isSuperAdmin($authUser)) {
            return true;
        }

        if (! $authUser instanceof User) {
            return false;
        }

        $ownSites = $authUser->sites()->pluck('sites.id')->all();

        return $ownSites !== []
            && $user->sites()->whereIn('sites.id', $ownSites)->exists();
    }

    private function isSuperAdmin(AuthUser $authUser): bool
    {
        return $authUser instanceof User && $authUser->hasRole('super_admin');
    }
}
