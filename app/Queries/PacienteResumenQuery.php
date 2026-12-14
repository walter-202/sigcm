<?php

declare(strict_types=1);

namespace App\Queries;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\MedicalConsultation;
use App\Models\Patient;
use App\Models\PatientAllergy;
use App\Models\PatientCondition;

/**
 * Consultas de lectura y memoización por instancia del resumen clínico del paciente.
 */
final class PacienteResumenQuery
{
    /** @var array<int, MedicalConsultation|null> */
    private array $latestConsultations = [];

    /** @var array<int, Appointment|null> */
    private array $nextAppointments = [];

    public function latestConsultation(Patient $patient): ?MedicalConsultation
    {
        $patientId = (int) $patient->getKey();

        if (! array_key_exists($patientId, $this->latestConsultations)) {
            $consultation = $patient->medicalConsultations()
                ->with(['doctor', 'observations.observationCode'])
                ->orderByDesc('occurred_at')
                ->first();

            $this->latestConsultations[$patientId] = $consultation instanceof MedicalConsultation ? $consultation : null;
        }

        return $this->latestConsultations[$patientId];
    }

    public function nextAppointment(Patient $patient): ?Appointment
    {
        $patientId = (int) $patient->getKey();

        if (! array_key_exists($patientId, $this->nextAppointments)) {
            $appointment = $patient->appointments()
                ->with('doctor')
                ->whereIn('status', AppointmentStatus::activeValues())
                ->orderBy('starts_at')
                ->first();

            $this->nextAppointments[$patientId] = $appointment instanceof Appointment ? $appointment : null;
        }

        return $this->nextAppointments[$patientId];
    }

    /**
     * @return array<int, string>
     */
    public function conditionOptions(int $patientId): array
    {
        return PatientCondition::query()
            ->where('patient_id', $patientId)
            ->orderBy('display')
            ->pluck('display', 'id')
            ->all();
    }

    /**
     * @return array{record_code: string, allergies: list<string>}|null
     */
    public function safetySummary(int $patientId): ?array
    {
        $patient = Patient::query()->with('clinicalRecord')->find($patientId);

        if (! $patient instanceof Patient) {
            return null;
        }

        $recordId = $patient->clinicalRecord?->getKey();
        $recordCode = $recordId !== null
            ? 'HC-'.str_pad((string) $recordId, 4, '0', STR_PAD_LEFT)
            : 'Sin historia abierta';

        $allergies = PatientAllergy::query()
            ->where('patient_id', $patientId)
            ->where('clinical_status', 'active')
            ->get(['substance', 'severity'])
            ->map(static function (PatientAllergy $allergy): string {
                $substance = (string) $allergy->getAttribute('substance');
                $severity = $allergy->getAttribute('severity');

                return filled($severity)
                    ? "{$substance} (".__("enums.allergy_severity.{$severity}").')'
                    : $substance;
            })
            ->values()
            ->all();

        return [
            'record_code' => $recordCode,
            'allergies' => $allergies,
        ];
    }
}
