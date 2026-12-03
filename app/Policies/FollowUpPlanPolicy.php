<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\FollowUpPlan;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Planes de seguimiento derivados de una consulta.
 *
 * Dato clínico: recepción no los consulta ni los edita. Programar la cita de
 * control desde el plan exige además permiso de citas, que se valida en la
 * acción correspondiente.
 * Permisos granulares opcionales para Shield: ViewAny:FollowUpPlan,
 * View:FollowUpPlan, Create:FollowUpPlan, Update:FollowUpPlan.
 */
class FollowUpPlanPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:FollowUpPlan')
            || $authUser->can('ViewAny:ClinicalRecord');
    }

    public function view(AuthUser $authUser, FollowUpPlan $followUpPlan): bool
    {
        return $authUser->can('View:FollowUpPlan')
            || $authUser->can('ViewAny:ClinicalRecord');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:FollowUpPlan')
            || $this->canWriteClinicalData($authUser);
    }

    public function update(AuthUser $authUser, FollowUpPlan $followUpPlan): bool
    {
        return $authUser->can('Update:FollowUpPlan')
            || $this->canWriteClinicalData($authUser);
    }

    public function delete(AuthUser $authUser, FollowUpPlan $followUpPlan): bool
    {
        return false;
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return false;
    }

    public function restore(AuthUser $authUser, FollowUpPlan $followUpPlan): bool
    {
        return $authUser->can('Restore:FollowUpPlan');
    }

    public function forceDelete(AuthUser $authUser, FollowUpPlan $followUpPlan): bool
    {
        return false;
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return false;
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:FollowUpPlan');
    }

    public function replicate(AuthUser $authUser, FollowUpPlan $followUpPlan): bool
    {
        return $authUser->can('Replicate:FollowUpPlan');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:FollowUpPlan');
    }

    private function canWriteClinicalData(AuthUser $authUser): bool
    {
        return $authUser->can('Update:ClinicalRecord');
    }
}
