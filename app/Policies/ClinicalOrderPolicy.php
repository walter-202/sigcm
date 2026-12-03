<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\ClinicalOrder;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Órdenes y solicitudes clínicas (estudios, procedimientos).
 *
 * Son datos clínicos: recepción no las consulta ni las edita. Se apoyan en los
 * permisos de historia clínica para no fragmentar la matriz de roles.
 * Permisos granulares opcionales para Shield: ViewAny:ClinicalOrder,
 * View:ClinicalOrder, Create:ClinicalOrder, Update:ClinicalOrder.
 */
class ClinicalOrderPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:ClinicalOrder')
            || $authUser->can('ViewAny:ClinicalRecord');
    }

    public function view(AuthUser $authUser, ClinicalOrder $clinicalOrder): bool
    {
        return $authUser->can('View:ClinicalOrder')
            || $authUser->can('ViewAny:ClinicalRecord');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:ClinicalOrder')
            || $this->canWriteClinicalData($authUser);
    }

    public function update(AuthUser $authUser, ClinicalOrder $clinicalOrder): bool
    {
        return $authUser->can('Update:ClinicalOrder')
            || $this->canWriteClinicalData($authUser);
    }

    /**
     * La historia clínica no se borra: la orden se anula, no se elimina.
     */
    public function delete(AuthUser $authUser, ClinicalOrder $clinicalOrder): bool
    {
        return false;
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return false;
    }

    public function restore(AuthUser $authUser, ClinicalOrder $clinicalOrder): bool
    {
        return $authUser->can('Restore:ClinicalOrder');
    }

    public function forceDelete(AuthUser $authUser, ClinicalOrder $clinicalOrder): bool
    {
        return false;
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return false;
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:ClinicalOrder');
    }

    public function replicate(AuthUser $authUser, ClinicalOrder $clinicalOrder): bool
    {
        return $authUser->can('Replicate:ClinicalOrder');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:ClinicalOrder');
    }

    private function canWriteClinicalData(AuthUser $authUser): bool
    {
        return $authUser->can('Update:ClinicalRecord');
    }
}
