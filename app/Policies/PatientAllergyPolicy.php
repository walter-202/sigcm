<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\PatientAllergy;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Alergias del paciente.
 *
 * Decisión de negocio: recepción SÍ consulta las alergias porque son un aviso de
 * seguridad del paciente, pero en solo lectura. Registrar o modificar alergias
 * exige permiso clínico (`Update:ClinicalRecord`); `Update:Patient` ya no alcanza.
 *
 * Permisos granulares opcionales para Shield: ViewAny:PatientAllergy,
 * View:PatientAllergy, Create:PatientAllergy, Update:PatientAllergy.
 */
class PatientAllergyPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:PatientAllergy')
            || $authUser->can('ViewAny:Patient')
            || $authUser->can('ViewAny:ClinicalRecord');
    }

    public function view(AuthUser $authUser, PatientAllergy $patientAllergy): bool
    {
        return $authUser->can('View:PatientAllergy')
            || $authUser->can('ViewAny:Patient')
            || $authUser->can('ViewAny:ClinicalRecord');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:PatientAllergy')
            || $this->canWriteClinicalData($authUser);
    }

    public function update(AuthUser $authUser, PatientAllergy $patientAllergy): bool
    {
        return $authUser->can('Update:PatientAllergy')
            || $this->canWriteClinicalData($authUser);
    }

    /**
     * La historia clínica no se borra: se corrige con un registro nuevo.
     */
    public function delete(AuthUser $authUser, PatientAllergy $patientAllergy): bool
    {
        return false;
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return false;
    }

    public function restore(AuthUser $authUser, PatientAllergy $patientAllergy): bool
    {
        return $authUser->can('Restore:PatientAllergy');
    }

    public function forceDelete(AuthUser $authUser, PatientAllergy $patientAllergy): bool
    {
        return false;
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return false;
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:PatientAllergy');
    }

    public function replicate(AuthUser $authUser, PatientAllergy $patientAllergy): bool
    {
        return $authUser->can('Replicate:PatientAllergy');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:PatientAllergy');
    }

    private function canWriteClinicalData(AuthUser $authUser): bool
    {
        return $authUser->can('Update:ClinicalRecord');
    }
}
