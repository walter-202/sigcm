<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Models\AuditEvent;
use App\Models\MedicalConsultation;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Registra la **lectura** de historia clínica de otra sede (P1-M).
 *
 * La historia clínica es compartida en toda la clínica: un médico de Norte
 * puede abrir la consulta de un paciente atendido en Central. Eso es correcto
 * clínicamente, pero debe quedar rastro de quién miró qué y desde dónde, para
 * poder auditarlo. La escritura sigue auditada por los triggers de la base.
 *
 * Solo se registran las lecturas **entre sedes**: las consultas de la propia
 * sede no generan ruido en la bitácora.
 */
final class ClinicalCrossSiteAccess
{
    public const string OPERATION = 'READ';

    /**
     * Deja el evento si el usuario no tiene ninguna de las sedes del registro.
     */
    public static function recordIfCrossSite(?User $user, MedicalConsultation $consultation): void
    {
        if ($user === null) {
            return;
        }

        if ($user->hasRole('super_admin')) {
            return;
        }

        $recordSiteIds = self::siteIdsForConsultation($consultation);

        if ($recordSiteIds === []) {
            return;
        }

        $userSiteIds = $user->sites()->pluck('sites.id')->map(fn (mixed $id): int => (int) $id)->all();

        if (array_intersect($recordSiteIds, $userSiteIds) !== []) {
            return;
        }

        self::record($user, $consultation, $recordSiteIds);
    }

    /**
     * @param  list<int>  $recordSiteIds
     */
    private static function record(User $user, MedicalConsultation $consultation, array $recordSiteIds): void
    {
        AuditEvent::query()->create([
            'actor_user_id' => $user->getKey(),
            'entity_name' => 'medical_consultations',
            'entity_id' => $consultation->getKey(),
            'operation' => self::OPERATION,
            'changed_fields' => [
                'access' => 'cross_site_read',
                'record_site_ids' => $recordSiteIds,
                'actor_site_ids' => $user->sites()->pluck('sites.id')->map(fn (mixed $id): int => (int) $id)->all(),
                'patient_id' => $consultation->getAttribute('patient_id'),
            ],
            'occurred_at' => now(),
        ]);
    }

    /**
     * Sedes del registro clínico: la de la cita de origen y, si la consulta no
     * cuelga de una cita, las sedes donde el paciente tiene historia.
     *
     * @return list<int>
     */
    public static function siteIdsForConsultation(MedicalConsultation $consultation): array
    {
        $appointment = $consultation->appointment;

        if ($appointment instanceof Model && $appointment->getAttribute('site_id') !== null) {
            return [(int) $appointment->getAttribute('site_id')];
        }

        $patient = $consultation->patient;

        if (! $patient instanceof Patient) {
            return [];
        }

        return $patient->appointments()
            ->withoutGlobalScopes()
            ->whereNotNull('site_id')
            ->distinct()
            ->pluck('site_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }
}
