<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Charge;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Cobros (#38): el cobro se crea desde la cita; no se crea ni se borra a mano.
 */
class ChargePolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:Charge');
    }

    public function view(AuthUser $authUser, Charge $charge): bool
    {
        return $authUser->can('View:Charge');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:Charge');
    }

    /**
     * Anular un cobro es una operación con dinero: solo administración.
     */
    public function update(AuthUser $authUser, Charge $charge): bool
    {
        return $authUser->can('Update:Charge')
            && method_exists($authUser, 'hasRole')
            && $authUser->hasRole('super_admin');
    }

    public function delete(AuthUser $authUser, Charge $charge): bool
    {
        return false;
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return false;
    }
}
