<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\PatientCondition;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Condiciones clínicas del paciente (diagnósticos CIE-10).
 *
 * Solo los roles clínicos las consultan y las registran; recepción no accede a
 * diagnósticos. Permisos para Shield: ViewAny:PatientCondition, View:PatientCondition,
 * Create:PatientCondition, Update:PatientCondition.
 */
class PatientConditionPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:PatientCondition')
            || $authUser->can('ViewAny:ClinicalRecord');
    }

    public function view(AuthUser $authUser, PatientCondition $patientCondition): bool
    {
        return $authUser->can('View:PatientCondition')
            || $authUser->can('ViewAny:ClinicalRecord');
    }

    public function create(AuthUser $authUser): bool
    {
        return $this->canWriteClinicalData($authUser);
    }

    public function update(AuthUser $authUser, PatientCondition $patientCondition): bool
    {
        return $this->canWriteClinicalData($authUser);
    }

    /**
     * La historia clínica no se borra: se corrige con una nota nueva.
     */
    public function delete(AuthUser $authUser, PatientCondition $patientCondition): bool
    {
        return false;
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return false;
    }

    public function restore(AuthUser $authUser, PatientCondition $patientCondition): bool
    {
        return $authUser->can('Restore:PatientCondition');
    }

    public function forceDelete(AuthUser $authUser, PatientCondition $patientCondition): bool
    {
        return false;
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return false;
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:PatientCondition');
    }

    public function replicate(AuthUser $authUser, PatientCondition $patientCondition): bool
    {
        return $authUser->can('Replicate:PatientCondition');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:PatientCondition');
    }

    private function canWriteClinicalData(AuthUser $authUser): bool
    {
        return $authUser->can('Update:ClinicalRecord');
    }
}
