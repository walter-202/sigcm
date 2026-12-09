<?php

declare(strict_types=1);

namespace App\Queries;

use App\Enums\EpisodeStatus;
use App\Models\CareEpisode;
use App\Models\Charge;
use App\Models\MedicalConsultation;
use App\Models\Service;
use Illuminate\Database\Eloquent\Builder;
use Walter\Cobros\CobrosServiceProvider;

/**
 * Opciones y reglas de elegibilidad para el modal de firma clínica.
 */
final class ConsultaFirmaOpcionesQuery
{
    public function canOfferCharge(MedicalConsultation $consultation): bool
    {
        if ($consultation->getAttribute('appointment_id') !== null) {
            return false;
        }

        /** @var class-string<Charge> $chargeModel */
        $chargeModel = CobrosServiceProvider::chargeModel();

        return ! $chargeModel::query()
            ->withoutGlobalScopes()
            ->where('reference', 'CONSULTA-'.$consultation->getKey())
            ->exists();
    }

    /**
     * @return array<int, string>
     */
    public function activeServices(): array
    {
        return Service::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * @return array<int, string>
     */
    public function activeEpisodesForPatient(int $patientId): array
    {
        return CareEpisode::query()
            ->whereHas('clinicalRecord', static fn (Builder $query): Builder => $query->where('patient_id', $patientId))
            ->where('status', EpisodeStatus::Active->value)
            ->orderByDesc('opened_at')
            ->pluck('title', 'id')
            ->all();
    }
}
