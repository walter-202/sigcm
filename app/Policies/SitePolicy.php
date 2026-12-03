<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Site;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Sedes (#36). El catálogo lo administra `super_admin`.
 *
 * El resto de roles solo pueden consultar las sedes que tienen asignadas, y no
 * crean ni modifican sedes.
 */
class SitePolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:Site');
    }

    public function view(AuthUser $authUser, Site $site): bool
    {
        return $authUser->can('View:Site')
            && $this->belongsToUserSite($authUser, $site);
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:Site');
    }

    public function update(AuthUser $authUser, Site $site): bool
    {
        // Administrar una sede incluye sus datos operativos (nombre, color,
        // dirección), pero no crear sedes nuevas ni cambiar la sede por defecto
        // de la clínica: eso sigue siendo de `super_admin`.
        return $authUser->can('Update:Site')
            && $this->belongsToUserSite($authUser, $site);
    }

    /**
     * Las sedes con operación no se borran: se desactivan.
     */
    public function delete(AuthUser $authUser, Site $site): bool
    {
        return false;
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return false;
    }

    public function restore(AuthUser $authUser, Site $site): bool
    {
        return false;
    }

    public function forceDelete(AuthUser $authUser, Site $site): bool
    {
        return false;
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return false;
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return false;
    }

    public function replicate(AuthUser $authUser, Site $site): bool
    {
        return false;
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:Site');
    }

    private function belongsToUserSite(AuthUser $authUser, Site $site): bool
    {
        if (method_exists($authUser, 'hasRole') && $authUser->hasRole('super_admin')) {
            return true;
        }

        return method_exists($authUser, 'sites')
            && $authUser->sites()->whereKey($site->getKey())->exists();
    }
}
