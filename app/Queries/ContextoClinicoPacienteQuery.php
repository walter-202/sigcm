<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Clinical\VitalSignAssessment;
use App\Enums\ConsultationStatus;
use App\Models\ClinicalObservation;
use App\Models\ConsultationDiagnosis;
use App\Models\MedicalConsultation;
use App\Models\Patient;
use App\Models\PatientAllergy;
use App\Models\PatientCondition;
use App\Models\PatientMedication;
use App\Support\Clinical\VitalSignEvaluator;
use App\Support\Sites\ClinicTimezone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Contexto clínico longitudinal del paciente para el panel lateral de consulta (#23).
 */
final class ContextoClinicoPacienteQuery
{
    /** @var array<string, array<string, mixed>|null> */
    private array $cache = [];

    public function __construct(
        private readonly VitalSignEvaluator $vitalEvaluator,
        private readonly ClinicTimezone $timezone,
    ) {}

    /**
     * @return array{
     *     patient: Patient,
     *     record_code: string,
     *     allergies: Collection<int, PatientAllergy>,
     *     has_severe_allergy: bool,
     *     conditions: Collection<int, PatientCondition>,
     *     medications: Collection<int, PatientMedication>,
     *     previous_vitals_date: string|null,
     *     previous_vitals: list<array{observation: ClinicalObservation, assessment: VitalSignAssessment}>,
     *     recent_consultations: Collection<int, MedicalConsultation>
     * }|null
     */
    public function forPatient(?int $patientId, ?int $excludeConsultationId = null): ?array
    {
        if ($patientId === null || $patientId <= 0) {
            return null;
        }

        $key = "{$patientId}:".($excludeConsultationId ?? 0);

        if (array_key_exists($key, $this->cache)) {
            return $this->cache[$key];
        }

        $patient = Patient::query()->with('clinicalRecord')->find($patientId);

        if (! $patient instanceof Patient) {
            return $this->cache[$key] = null;
        }

        $recordId = $patient->clinicalRecord?->getKey();
        $recordCode = $recordId !== null
            ? 'HC-'.str_pad((string) $recordId, 4, '0', STR_PAD_LEFT)
            : (string) __('sigcm.patients.no_record');

        $allergies = PatientAllergy::query()
            ->where('patient_id', $patientId)
            ->where('clinical_status', 'active')
            ->orderByRaw("CASE severity WHEN 'severe' THEN 1 WHEN 'moderate' THEN 2 WHEN 'mild' THEN 3 ELSE 4 END ASC")
            ->orderBy('id')
            ->get();

        $hasSevereAllergy = $allergies->contains(
            static fn (PatientAllergy $allergy): bool => $allergy->getAttribute('severity') === 'severe',
        );

        $conditions = PatientCondition::query()
            ->where('patient_id', $patientId)
            ->where('clinical_status', 'active')
            ->orderBy('display')
            ->get();

        $medications = PatientMedication::query()
            ->where('patient_id', $patientId)
            ->where('status', 'active')
            ->orderByDesc('recorded_at')
            ->get();

        $recentConsultations = MedicalConsultation::query()
            ->with([
                'doctor',
                'diagnoses',
                'observations.observationCode',
                'prescriptions.items',
            ])
            ->where('patient_id', $patientId)
            ->where('status', ConsultationStatus::Signed->value)
            ->when(
                $excludeConsultationId !== null,
                static fn (Builder $query): Builder => $query->whereKeyNot($excludeConsultationId),
            )
            ->orderByDesc('occurred_at')
            ->limit(3)
            ->get();

        $latestWithVitals = $recentConsultations->first(
            static fn (MedicalConsultation $consultation): bool => $consultation->observations->isNotEmpty(),
        );

        $previousVitalsDate = null;
        $previousVitals = [];

        if ($latestWithVitals instanceof MedicalConsultation) {
            $tz = $this->timezone->forCurrentSite();
            $previousVitalsDate = $latestWithVitals->occurred_at->setTimezone($tz)->format('d/m/Y H:i');

            $previousVitals = $latestWithVitals->observations
                ->map(fn (ClinicalObservation $obs): array => [
                    'observation' => $obs,
                    'assessment' => $this->vitalEvaluator->evaluateObservation($obs),
                ])
                ->values()
                ->all();
        }

        return $this->cache[$key] = [
            'patient' => $patient,
            'record_code' => $recordCode,
            'allergies' => $allergies,
            'has_severe_allergy' => $hasSevereAllergy,
            'conditions' => $conditions,
            'medications' => $medications,
            'previous_vitals_date' => $previousVitalsDate,
            'previous_vitals' => $previousVitals,
            'recent_consultations' => $recentConsultations,
        ];
    }

    public function primaryDiagnosisLabel(MedicalConsultation $consultation): string
    {
        $primary = $consultation->diagnoses->firstWhere('is_primary', true)
            ?? $consultation->diagnoses->first();

        if (! $primary instanceof ConsultationDiagnosis) {
            return (string) __('sigcm.consultation.context_panel.no_diagnosis_label');
        }

        $code = filled($primary->code) ? "{$primary->code} · " : '';

        return "{$code}{$primary->diagnosis_text}";
    }
}
