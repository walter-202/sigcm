<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\ConsultationAmendment;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Enmiendas a consultas firmadas.
 *
 * Son append-only y de trazabilidad clínica: se crean, nunca se editan ni se
 * borran. Recepción no las consulta.
 * Permisos granulares opcionales para Shield: ViewAny:ConsultationAmendment,
 * View:ConsultationAmendment, Create:ConsultationAmendment.
 */
class ConsultationAmendmentPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:ConsultationAmendment')
            || $authUser->can('ViewAny:ClinicalRecord');
    }

    public function view(AuthUser $authUser, ConsultationAmendment $consultationAmendment): bool
    {
        return $authUser->can('View:ConsultationAmendment')
            || $authUser->can('ViewAny:ClinicalRecord');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:ConsultationAmendment')
            || $this->canWriteClinicalData($authUser);
    }

    /**
     * Las enmiendas son inmutables (trigger append-only en la base).
     */
    public function update(AuthUser $authUser, ConsultationAmendment $consultationAmendment): bool
    {
        return false;
    }

    public function delete(AuthUser $authUser, ConsultationAmendment $consultationAmendment): bool
    {
        return false;
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return false;
    }

    public function restore(AuthUser $authUser, ConsultationAmendment $consultationAmendment): bool
    {
        return false;
    }

    public function forceDelete(AuthUser $authUser, ConsultationAmendment $consultationAmendment): bool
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

    public function replicate(AuthUser $authUser, ConsultationAmendment $consultationAmendment): bool
    {
        return false;
    }

    public function reorder(AuthUser $authUser): bool
    {
        return false;
    }

    private function canWriteClinicalData(AuthUser $authUser): bool
    {
        return $authUser->can('Update:ClinicalRecord');
    }
}
