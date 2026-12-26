<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\MedicalConsultation;
use App\Models\Patient;
use App\Models\PatientConsent;
use App\Models\User;

final class PatientConsentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->is_active && ! $user->hasRole('recepcion')
            && $user->can('ViewAny:ClinicalRecord')
            && (($user->hasRole('medico') && $user->doctor?->is_active)
                || MedicalConsultationPolicy::hasSignOnBehalfPermission($user));
    }

    public function view(User $user, PatientConsent $consent): bool
    {
        return $this->viewAny($user) && $user->can('view', $consent->patient)
            && ($consent->consultation === null || $user->can('view', $consent->consultation));
    }

    public function record(User $user, Patient $patient, ?MedicalConsultation $consultation = null): bool
    {
        if (! $this->viewAny($user) || ! $user->can('view', $patient)
            || ! MedicalConsultationPolicy::allowsRegisterAndSign($user)) {
            return false;
        }

        // La constancia se anexa sin editar la consulta, incluso cuando ya se firmó.
        return $consultation === null || ($consultation->patient_id === $patient->id
            && $user->can('view', $consultation)
            && (MedicalConsultationPolicy::doctorIdFor($user) === $consultation->doctor_id
                || MedicalConsultationPolicy::hasSignOnBehalfPermission($user)));
    }

    public function revoke(User $user, PatientConsent $consent): bool
    {
        return $consent->revoked_at === null && $this->record($user, $consent->patient, $consent->consultation);
    }
}
