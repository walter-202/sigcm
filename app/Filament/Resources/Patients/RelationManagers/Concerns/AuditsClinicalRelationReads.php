<?php

declare(strict_types=1);

namespace App\Filament\Resources\Patients\RelationManagers\Concerns;

use App\Models\Patient;
use App\Models\User;
use App\Support\Audit\ClinicalAccess;
use App\Support\Audit\ClinicalCrossSiteAccess;
use Illuminate\Support\Facades\Auth;

/**
 * Audita la lectura entre sedes de una relación clínica del paciente.
 *
 * El expediente es compartido (P1-M): abrir alergias, condiciones, medicación o
 * documentos de un paciente atendido en otra sede es correcto, y deja un evento
 * `READ` en `audit_events` con una ventana de deduplicación para que recargar no
 * infle la bitácora.
 */
trait AuditsClinicalRelationReads
{
    /**
     * Tabla de la relación clínica (la misma que usan los triggers).
     */
    protected static function auditedRelationTable(): string
    {
        return match (static::$relationship) {
            'allergies' => 'patient_allergies',
            'conditions' => 'patient_conditions',
            'medications' => 'patient_medications',
            'documents' => 'clinical_documents',
            'consents' => 'patient_consents',
            'medicalConsultations' => 'medical_consultations',
            'clinicalOrders' => 'clinical_orders',
            'prescriptions' => 'prescriptions',
            'referrals' => 'referrals',
            default => 'patients',
        };
    }

    public function mount(): void
    {
        parent::mount();

        $user = Auth::user();
        $patient = $this->getOwnerRecord();

        if ($user instanceof User && $patient instanceof Patient) {
            ClinicalAccess::record($user, $patient->id, static::auditedRelationTable(), null);
            ClinicalCrossSiteAccess::recordRelationReadIfCrossSite(
                $user,
                $patient,
                static::auditedRelationTable(),
            );
        }
    }
}
