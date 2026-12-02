<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Referral;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Interconsultas a otra especialidad o servicio.
 *
 * Dato clínico: recepción no las consulta ni las edita.
 * Permisos granulares opcionales para Shield: ViewAny:Referral, View:Referral,
 * Create:Referral, Update:Referral.
 */
class ReferralPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:Referral')
            || $authUser->can('ViewAny:ClinicalRecord');
    }

    public function view(AuthUser $authUser, Referral $referral): bool
    {
        return $authUser->can('View:Referral')
            || $authUser->can('ViewAny:ClinicalRecord');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:Referral')
            || $this->canWriteClinicalData($authUser);
    }

    public function update(AuthUser $authUser, Referral $referral): bool
    {
        return $authUser->can('Update:Referral')
            || $this->canWriteClinicalData($authUser);
    }

    public function delete(AuthUser $authUser, Referral $referral): bool
    {
        return false;
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return false;
    }

    public function restore(AuthUser $authUser, Referral $referral): bool
    {
        return $authUser->can('Restore:Referral');
    }

    public function forceDelete(AuthUser $authUser, Referral $referral): bool
    {
        return false;
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return false;
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:Referral');
    }

    public function replicate(AuthUser $authUser, Referral $referral): bool
    {
        return $authUser->can('Replicate:Referral');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:Referral');
    }

    private function canWriteClinicalData(AuthUser $authUser): bool
    {
        return $authUser->can('Update:ClinicalRecord');
    }
}
