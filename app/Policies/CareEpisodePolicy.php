<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\CareEpisode;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Episodios clínicos de la historia longitudinal.
 *
 * Dato clínico: recepción no los consulta ni los edita.
 * Permisos granulares opcionales para Shield: ViewAny:CareEpisode,
 * View:CareEpisode, Create:CareEpisode, Update:CareEpisode.
 */
class CareEpisodePolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:CareEpisode')
            || $authUser->can('ViewAny:ClinicalRecord');
    }

    public function view(AuthUser $authUser, CareEpisode $careEpisode): bool
    {
        return $authUser->can('View:CareEpisode')
            || $authUser->can('ViewAny:ClinicalRecord');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:CareEpisode')
            || $this->canWriteClinicalData($authUser);
    }

    public function update(AuthUser $authUser, CareEpisode $careEpisode): bool
    {
        return $authUser->can('Update:CareEpisode')
            || $this->canWriteClinicalData($authUser);
    }

    public function delete(AuthUser $authUser, CareEpisode $careEpisode): bool
    {
        return false;
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return false;
    }

    public function restore(AuthUser $authUser, CareEpisode $careEpisode): bool
    {
        return $authUser->can('Restore:CareEpisode');
    }

    public function forceDelete(AuthUser $authUser, CareEpisode $careEpisode): bool
    {
        return false;
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return false;
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:CareEpisode');
    }

    public function replicate(AuthUser $authUser, CareEpisode $careEpisode): bool
    {
        return $authUser->can('Replicate:CareEpisode');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:CareEpisode');
    }

    private function canWriteClinicalData(AuthUser $authUser): bool
    {
        return $authUser->can('Update:ClinicalRecord');
    }
}
