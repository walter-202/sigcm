<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\ClinicalRecord;
use App\Models\MedicalConsultation;
use App\Models\Patient;
use Illuminate\Support\Facades\DB;

/**
 * Consulta de lectura contextual sobre `audit_events` para fichas clínicas y consultas.
 */
final class AuditoriaContextualQuery
{
    /**
     * @return array<int, object>
     */
    public function forConsultation(MedicalConsultation $consultation): array
    {
        return $this->fetch([
            'medical_consultations' => [$consultation->id],
            'consultation_amendments' => $consultation->amendments()->pluck('id')->all(),
            'prescriptions' => $consultation->prescriptions()->pluck('id')->all(),
            'clinical_documents' => $consultation->documents()->pluck('id')->all(),
        ]);
    }

    /**
     * @return array<int, object>
     */
    public function forPatient(Patient $patient): array
    {
        $record = $patient->clinicalRecord;

        return $this->fetch([
            'patients' => [$patient->id],
            'clinical_records' => $record instanceof ClinicalRecord ? [$record->id] : [],
            'care_episodes' => $record instanceof ClinicalRecord ? $record->careEpisodes()->pluck('id')->all() : [],
            'patient_allergies' => $patient->allergies()->pluck('id')->all(),
            'patient_conditions' => $patient->conditions()->pluck('id')->all(),
            'appointments' => $patient->appointments()->pluck('id')->all(),
            'medical_consultations' => $patient->medicalConsultations()->pluck('id')->all(),
            'prescriptions' => $patient->prescriptions()->pluck('prescriptions.id')->all(),
            'clinical_documents' => $patient->documents()->pluck('id')->all(),
        ]);
    }

    /**
     * @param  array<string, array<int, int|string>>  $entityMap
     * @return array<int, object>
     */
    private function fetch(array $entityMap, int $limit = 40): array
    {
        $filtered = array_filter($entityMap, static fn (array $ids): bool => $ids !== []);

        if ($filtered === []) {
            return [];
        }

        return DB::table('audit_events as ae')
            ->leftJoin('users as u', 'u.id', '=', 'ae.actor_user_id')
            ->where(function ($outer) use ($filtered): void {
                foreach ($filtered as $entityName => $ids) {
                    $outer->orWhere(function ($sub) use ($entityName, $ids): void {
                        $sub->where('ae.entity_name', $entityName)
                            ->whereIn('ae.entity_id', array_map('intval', $ids));
                    });
                }
            })
            ->orderByDesc('ae.id')
            ->limit($limit)
            ->get([
                'ae.id',
                'ae.entity_name',
                'ae.entity_id',
                'ae.operation',
                'ae.actor_user_id',
                DB::raw('ae.changed_fields::text AS changed_fields_json'),
                'ae.occurred_at',
                DB::raw("COALESCE(u.name || ' (' || u.email || ')', 'Sistema / Proceso interno') AS actor_label"),
            ])
            ->all();
    }
}
