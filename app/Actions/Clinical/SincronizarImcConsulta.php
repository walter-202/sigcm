<?php

declare(strict_types=1);

namespace App\Actions\Clinical;

use App\Enums\ConsultationStatus;
use App\Models\ClinicalObservation;
use App\Models\MedicalConsultation;
use App\Support\Clinical\VitalSignEvaluator;

/**
 * Calcula y persiste el IMC (`bmi`) desde peso y talla de una consulta (#24).
 */
final class SincronizarImcConsulta
{
    public function __construct(
        private readonly VitalSignEvaluator $evaluator,
    ) {}

    public function handle(MedicalConsultation $consultation): void
    {
        if ($consultation->status === ConsultationStatus::Signed) {
            return;
        }

        $observations = $consultation->observations()
            ->whereIn('code', ['weight', 'height'])
            ->orderBy('id')
            ->get(['code', 'value_number'])
            ->map(static fn (ClinicalObservation $obs): array => [
                'code' => (string) $obs->getAttribute('code'),
                'value_number' => $obs->getAttribute('value_number'),
            ])
            ->all();

        $bmi = $this->evaluator->computeBmiFromRows($observations);

        if ($bmi === null) {
            $consultation->observations()->where('code', 'bmi')->delete();

            return;
        }

        $unit = $this->evaluator->unitFor('bmi') ?? 'kg/m²';

        ClinicalObservation::query()->updateOrCreate(
            [
                'consultation_id' => $consultation->getKey(),
                'code' => 'bmi',
            ],
            [
                'value_number' => $bmi,
                'value_text' => null,
                'unit_code' => $unit,
                'observed_at' => now(),
                'created_at' => now(),
            ],
        );
    }
}
