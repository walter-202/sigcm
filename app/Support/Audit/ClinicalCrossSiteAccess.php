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
 * puede abrir la consulta o el expediente de un paciente atendido en Central.
 * Eso es correcto clínicamente, pero debe quedar rastro de quién miró qué y
 * desde dónde.
 *
 * Dos reglas para que la bitácora sea útil y no ruido:
 * - solo se registran lecturas **entre sedes**;
 * - la misma persona sobre el mismo registro no deja dos filas dentro de la
 *   ventana de deduplicación (recargar la ficha no infla la bitácora).
 */
final class ClinicalCrossSiteAccess
{
    public const string OPERATION = 'READ';

    /**
     * Ventana durante la cual una recarga no vuelve a registrar la misma lectura.
     */
    public const int DEDUP_MINUTES = 10;

    /**
     * Deja el evento si el usuario no tiene ninguna de las sedes del registro.
     */
    public static function recordIfCrossSite(?User $user, MedicalConsultation $consultation): void
    {
        if ($user === null || $user->hasRole('super_admin')) {
            return;
        }

        $recordSiteIds = self::siteIdsForConsultation($consultation);

        if ($recordSiteIds === []) {
            return;
        }

        if (! self::isCrossSite($user, $recordSiteIds)) {
            return;
        }

        self::record($user, 'medical_consultations', (int) $consultation->getKey(), [
            'access' => 'cross_site_read',
            'patient_id' => $consultation->getAttribute('patient_id'),
            'record_site_ids' => $recordSiteIds,
            'actor_site_ids' => self::siteIdsForUser($user),
        ]);
    }

    /**
     * Lectura del expediente de un paciente desde otra sede.
     *
     * El expediente incluye alergias, condiciones, medicación y documentos: se
     * audita la lectura del paciente y cada relación clínica que se consulta.
     */
    public static function recordPatientReadIfCrossSite(?User $user, Patient $patient): void
    {
        if ($user === null || $user->hasRole('super_admin')) {
            return;
        }

        $recordSiteIds = self::siteIdsForPatient($patient);

        if ($recordSiteIds === []) {
            return;
        }

        if (! self::isCrossSite($user, $recordSiteIds)) {
            return;
        }

        self::record($user, 'patients', (int) $patient->getKey(), [
            'access' => 'cross_site_read',
            'patient_id' => $patient->getKey(),
            'record_site_ids' => $recordSiteIds,
            'actor_site_ids' => self::siteIdsForUser($user),
        ]);
    }

    /**
     * Lectura de una relación clínica del paciente (alergias, condiciones,
     * medicación, documentos). Se usa la tabla de la relación, igual que los
     * triggers de escritura.
     */
    public static function recordRelationReadIfCrossSite(?User $user, Patient $patient, string $relationTable, ?int $relatedId = null): void
    {
        if ($user === null || $user->hasRole('super_admin')) {
            return;
        }

        $recordSiteIds = self::siteIdsForPatient($patient);

        if ($recordSiteIds === [] || ! self::isCrossSite($user, $recordSiteIds)) {
            return;
        }

        $entityId = $relatedId ?? (int) $patient->getKey();

        self::record($user, $relationTable, $entityId, [
            'access' => 'cross_site_read',
            'patient_id' => $patient->getKey(),
            'related_table' => $relationTable,
            'record_site_ids' => $recordSiteIds,
            'actor_site_ids' => self::siteIdsForUser($user),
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

        return $patient instanceof Patient ? self::siteIdsForPatient($patient) : [];
    }

    /**
     * @return list<int>
     */
    public static function siteIdsForPatient(Patient $patient): array
    {
        /** @var list<int> $ids */
        $ids = $patient->appointments()
            ->withoutGlobalScopes()
            ->whereNotNull('site_id')
            ->distinct()
            ->pluck('site_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        return $ids;
    }

    /**
     * @param  list<int>  $recordSiteIds
     */
    private static function isCrossSite(User $user, array $recordSiteIds): bool
    {
        $userSiteIds = self::siteIdsForUser($user);

        return array_intersect($recordSiteIds, $userSiteIds) === [];
    }

    /**
     * @return list<int>
     */
    private static function siteIdsForUser(User $user): array
    {
        /** @var list<int> $ids */
        $ids = $user->sites()->pluck('sites.id')->map(fn (mixed $id): int => (int) $id)->all();

        return $ids;
    }

    /**
     * Escribe el evento salvo que ya exista uno idéntico dentro de la ventana.
     *
     * @param  array<string, mixed>  $payload
     */
    private static function record(User $user, string $entityName, int $entityId, array $payload): void
    {
        $alreadyLogged = AuditEvent::query()
            ->where('actor_user_id', $user->getKey())
            ->where('entity_name', $entityName)
            ->where('entity_id', $entityId)
            ->where('operation', self::OPERATION)
            ->where('occurred_at', '>=', now()->subMinutes(self::DEDUP_MINUTES))
            ->exists();

        if ($alreadyLogged) {
            return;
        }

        AuditEvent::query()->create([
            'actor_user_id' => $user->getKey(),
            'entity_name' => $entityName,
            'entity_id' => $entityId,
            'operation' => self::OPERATION,
            'changed_fields' => $payload,
            'occurred_at' => now(),
        ]);
    }
}
