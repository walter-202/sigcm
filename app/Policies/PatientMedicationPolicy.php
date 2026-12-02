<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\PatientMedication;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Medicación habitual del paciente.
 *
 * Solo los roles clínicos la consultan y la registran; recepción no accede a la
 * medicación del paciente. Permisos para Shield: ViewAny:PatientMedication,
 * View:PatientMedication, Create:PatientMedication, Update:PatientMedication.
 */
class PatientMedicationPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:PatientMedication')
            || $authUser->can('ViewAny:ClinicalRecord');
    }

    public function view(AuthUser $authUser, PatientMedication $patientMedication): bool
    {
        return $authUser->can('View:PatientMedication')
            || $authUser->can('ViewAny:ClinicalRecord');
    }

    public function create(AuthUser $authUser): bool
    {
        return $this->canWriteClinicalData($authUser);
    }

    public function update(AuthUser $authUser, PatientMedication $patientMedication): bool
    {
        return $this->canWriteClinicalData($authUser);
    }

    /**
     * La historia clínica no se borra: se corrige con una nota nueva.
     */
    public function delete(AuthUser $authUser, PatientMedication $patientMedication): bool
    {
        return false;
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return false;
    }

    public function restore(AuthUser $authUser, PatientMedication $patientMedication): bool
    {
        return $authUser->can('Restore:PatientMedication');
    }

    public function forceDelete(AuthUser $authUser, PatientMedication $patientMedication): bool
    {
        return false;
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return false;
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:PatientMedication');
    }

    public function replicate(AuthUser $authUser, PatientMedication $patientMedication): bool
    {
        return $authUser->can('Replicate:PatientMedication');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:PatientMedication');
    }

    private function canWriteClinicalData(AuthUser $authUser): bool
    {
        return $authUser->can('Update:ClinicalRecord');
    }
}
