<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Service;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Catálogo de servicios (#37): lo administra `super_admin`; el resto consulta.
 *
 * Un administrador de sede crea y edita el catálogo, pero solo puede publicar
 * precios de su propia sede (lo acota `ServicePricePolicy`).
 */
class ServicePolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:Service');
    }

    public function view(AuthUser $authUser, Service $service): bool
    {
        return $authUser->can('View:Service');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:Service');
    }

    public function update(AuthUser $authUser, Service $service): bool
    {
        return $authUser->can('Update:Service');
    }

    /**
     * Un servicio con precios y cobros no se borra: se desactiva.
     */
    public function delete(AuthUser $authUser, Service $service): bool
    {
        return false;
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return false;
    }
}
