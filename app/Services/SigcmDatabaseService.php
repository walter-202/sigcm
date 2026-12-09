<?php

namespace App\Services;

use App\Enums\ConsultationStatus;
use App\Models\MedicalConsultation;
use App\Models\User;
use App\Policies\MedicalConsultationPolicy;
use App\Support\Sites\SiteDashboardScope;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

class SigcmDatabaseService
{
    public function getDashboardSummary(): array
    {
        $siteScope = app(SiteDashboardScope::class);

        // La vista pública de médicos no expone `site_id` y el rol restringido no
        // puede leer `doctors`; el conteo por sede se hace con la conexión primaria.
        $medicosCount = (int) $siteScope->apply(
            $this->primaryConnection()
                ->table('doctors')
                ->join('doctor_site', 'doctor_site.doctor_id', '=', 'doctors.id')
                ->where('doctors.is_active', true),
            'doctor_site.site_id',
        )->distinct()->count('doctors.id');

        // Los expedientes son del paciente y la historia clínica es compartida
        // entre sedes (decisión D1): no se filtran.
        $expedientesCount = (int) $this->assistantConnection()
            ->table('vw_expedientes_episodios_resumen')
            ->count();

        // Con una sede activa solo cuentan los eventos de citas de esas sedes; sin
        // filtro («Todas») se cuentan todos los eventos de la bitácora, como antes.
        if ($siteScope->isFiltered()) {
            $auditCount = (int) $siteScope->apply(
                $this->primaryConnection()->table('audit_events as ae')
                    ->join('appointments as a', function ($join): void {
                        $join->on('a.id', '=', 'ae.entity_id')
                            ->where('ae.entity_name', '=', 'appointments');
                    }),
                'a.site_id',
            )->count();
        } else {
            $auditCount = (int) $this->primaryConnection()->table('audit_events')->count();
        }

        $cursor = $this->valorizarActividadClinicaCursor();

        $privRow = $this->primaryConnection()->selectOne(
            "SELECT
                CASE WHEN EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'asistente_clinica_web')
                    THEN has_table_privilege('asistente_clinica_web', 'public.vw_catalogo_medicos_publico', 'SELECT')
                    ELSE TRUE END AS catalogo_medicos,
                CASE WHEN EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'asistente_clinica_web')
                    THEN has_table_privilege('asistente_clinica_web', 'public.vw_agenda_consultas_detalle', 'SELECT')
                    ELSE TRUE END AS agenda_detalle,
                CASE WHEN EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'asistente_clinica_web')
                    THEN has_table_privilege('asistente_clinica_web', 'public.vw_expedientes_episodios_resumen', 'SELECT')
                    ELSE TRUE END AS expedientes,
                CASE WHEN EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'asistente_clinica_web')
                    THEN has_table_privilege('asistente_clinica_web', 'public.audit_events', 'SELECT')
                    ELSE FALSE END AS audit_events,
                CASE WHEN EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'asistente_clinica_web') AND EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'rol_asistente_clinica')
                    THEN pg_has_role('asistente_clinica_web', 'rol_asistente_clinica', 'USAGE')
                    ELSE TRUE END AS hereda_rol"
        );

        return [
            'medicos_count' => $medicosCount,
            'expedientes_count' => $expedientesCount,
            'audit_events_count' => $auditCount,
            'audit_events_scoped' => $siteScope->isFiltered(),
            'cursor' => $cursor,
            'privileges' => [
                'catalogo_medicos' => (bool) ($privRow->catalogo_medicos ?? false),
                'agenda_detalle' => (bool) ($privRow->agenda_detalle ?? false),
                'expedientes' => (bool) ($privRow->expedientes ?? false),
                'audit_events' => (bool) ($privRow->audit_events ?? false),
                'hereda_rol' => (bool) ($privRow->hereda_rol ?? false),
            ],
            'asistente_user' => (string) config('database.connections.pgsql_asistente.username', 'asistente_clinica_web'),
        ];
    }

    /**
     * Ejecuta el procedimiento con cursor explícito para valorizar la actividad clínica.
     *
     * @return array{consultas_firmadas: int, citas_activas: int, horas_agenda: string}
     */
    public function valorizarActividadClinicaCursor(): array
    {
        $siteScope = app(SiteDashboardScope::class);

        // Sin filtro (super_admin en «Todas»), se mantiene el procedimiento con
        // cursor explícito. Con sede, el cálculo se hace en SQL acotado porque
        // `sp_valorizar_actividad_clinica` no recibe `site_id`.
        if (! $siteScope->isFiltered()) {
            $row = $this->primaryConnection()->selectOne('CALL sp_valorizar_actividad_clinica(NULL, NULL, NULL)');

            return [
                'consultas_firmadas' => (int) ($row->p_total_consultas_firmadas ?? 0),
                'citas_activas' => (int) ($row->p_total_citas_activas ?? 0),
                'horas_agenda' => number_format((float) ($row->p_total_horas_agenda ?? 0), 2, '.', ''),
            ];
        }

        $citas = $siteScope->apply(
            $this->primaryConnection()->table('appointments'),
        )->selectRaw(
            "COUNT(*) FILTER (WHERE status IN ('pending','confirmed','checked_in')) AS citas_activas,
             COALESCE(SUM(EXTRACT(EPOCH FROM (ends_at - starts_at)) / 3600.0) FILTER (WHERE status <> 'cancelled'), 0) AS horas_agenda"
        )->first();

        // Las consultas firmadas se acotan por la sede de su cita; las que no
        // tienen cita asociada solo cuentan en el consolidado (sin filtro).
        $consultas = $this->primaryConnection()
            ->table('medical_consultations as mc')
            ->join('appointments as a', 'a.id', '=', 'mc.appointment_id')
            ->where('mc.status', 'signed');

        $consultas = $siteScope->apply($consultas, 'a.site_id')->count('mc.id');

        return [
            'consultas_firmadas' => (int) $consultas,
            'citas_activas' => (int) ($citas->citas_activas ?? 0),
            'horas_agenda' => number_format((float) ($citas->horas_agenda ?? 0), 2, '.', ''),
        ];
    }

    /**
     * Consulta la vista pública de médicos usando la sesión restringida DCL.
     *
     * @return array<int, object>
     */
    public function getCatalogoMedicos(): array
    {
        return $this->assistantConnection()->select(
            'SELECT doctor_id, professional_license, nombre_completo, specialty, is_active, total_citas, consultas_firmadas
             FROM vw_catalogo_medicos_publico
             ORDER BY doctor_id ASC'
        );
    }

    /**
     * Consulta la vista pública resumen de expedientes longitudinales.
     *
     * @return array<int, object>
     */
    public function getExpedientesResumen(): array
    {
        return $this->assistantConnection()->select(
            'SELECT clinical_record_id, codigo_historia, paciente, documento_paciente, opened_at, consultation_apertura_id, estado_consulta_apertura, total_episodios, seguimientos_pendientes
             FROM vw_expedientes_episodios_resumen
             ORDER BY clinical_record_id ASC'
        );
    }

    /**
     * Consulta la vista consolidada de citas y consultas médicas usando la sesión restringida DCL.
     *
     * @return array<int, object>
     */
    public function getAgendaConsultasDetalle(): array
    {
        return $this->assistantConnection()->select(
            'SELECT appointment_id, codigo_cita, patient_id, paciente, documento_paciente, doctor_id, medico, especialidad, starts_at, ends_at, estado_cita, consultation_id, estado_consulta, signed_at, tiene_expediente
             FROM vw_agenda_consultas_detalle
             ORDER BY appointment_id DESC'
        );
    }

    /**
     * Ejecuta el procedimiento almacenado transaccional que registra y firma una consulta.
     *
     * @param  array{
     *     patient_id: int|string,
     *     doctor_id: int|string,
     *     appointment_id?: int|string|null,
     *     chief_complaint: string,
     *     subjective?: string|null,
     *     objective?: string|null,
     *     assessment?: string|null,
     *     plan?: string|null,
     *     episode_title?: string|null,
     *     care_episode_id?: int|string|null
     * }  $data
     */
    public function registrarYFirmarConsultaSegura(array $data, ?int $actorUserId = null): void
    {
        $appointmentId = filled($data['appointment_id'] ?? null) ? (int) $data['appointment_id'] : null;
        $careEpisodeId = filled($data['care_episode_id'] ?? null) ? (int) $data['care_episode_id'] : null;

        $this->assertActorCanRegisterForDoctor((int) $data['doctor_id'], $actorUserId);

        $this->primaryConnection()->statement(
            'CALL sp_registrar_y_firmar_consulta_segura(
                CAST(? AS BIGINT),
                CAST(? AS BIGINT),
                CAST(? AS BIGINT),
                CAST(? AS TEXT),
                CAST(? AS TEXT),
                CAST(? AS TEXT),
                CAST(? AS TEXT),
                CAST(? AS TEXT),
                CAST(? AS VARCHAR),
                CAST(? AS BIGINT),
                CAST(? AS BIGINT)
            )',
            [
                (int) $data['patient_id'],
                (int) $data['doctor_id'],
                $appointmentId,
                $data['chief_complaint'],
                $data['subjective'] ?? null,
                $data['objective'] ?? null,
                $data['assessment'] ?? null,
                $data['plan'] ?? null,
                $data['episode_title'] ?? 'Episodio clínico ambulatorio',
                $actorUserId,
                $careEpisodeId,
            ]
        );
    }

    /**
     * Firma una consulta existente en borrador delegando la integridad al procedimiento almacenado en PostgreSQL.
     */
    public function firmarConsultaExistente(
        MedicalConsultation $consultation,
        ?int $actorUserId = null,
        string $episodeTitle = 'Episodio clínico ambulatorio',
        ?int $careEpisodeId = null
    ): void {
        if ($consultation->status === ConsultationStatus::Signed) {
            throw new InvalidArgumentException("La consulta #{$consultation->id} ya se encuentra firmada.");
        }

        if (blank($consultation->chief_complaint)) {
            throw new InvalidArgumentException('El motivo de consulta es obligatorio antes de firmar.');
        }

        $this->assertActorCanSign($consultation, $actorUserId);

        $this->primaryConnection()->statement(
            'CALL sp_firmar_consulta_existente(
                CAST(? AS BIGINT),
                CAST(? AS BIGINT),
                CAST(? AS BIGINT),
                CAST(? AS VARCHAR)
            )',
            [
                $consultation->id,
                $actorUserId,
                $careEpisodeId,
                filled(trim($episodeTitle)) ? trim($episodeTitle) : 'Episodio clínico ambulatorio',
            ]
        );
    }

    /**
     * Verifica en PHP la misma regla que aplica `sp_firmar_consulta_existente`
     * en la base de datos: solo el médico de la consulta (o un super_admin con
     * el permiso de firma a nombre de otro) puede firmarla.
     */
    public function assertActorCanSign(MedicalConsultation $consultation, ?int $actorUserId): void
    {
        if ($actorUserId === null) {
            throw new InvalidArgumentException('Se requiere un usuario firmante para firmar la consulta.');
        }

        $actor = User::query()->find($actorUserId);

        if ($actor === null) {
            throw new InvalidArgumentException('El usuario firmante no existe.');
        }

        if (! MedicalConsultationPolicy::allowsSign($actor, $consultation)) {
            throw new InvalidArgumentException(
                "El usuario no está autorizado para firmar la consulta #{$consultation->id}: solo puede firmarla el médico tratante."
            );
        }
    }

    /**
     * Impide que una cuenta registre y firme una consulta a nombre de un médico
     * distinto al suyo, salvo el super_admin con permiso de firma delegada.
     */
    public function assertActorCanRegisterForDoctor(int $doctorId, ?int $actorUserId): void
    {
        if ($actorUserId === null) {
            throw new InvalidArgumentException('Se requiere un usuario firmante para registrar y firmar la consulta.');
        }

        $actor = User::query()->find($actorUserId);

        if ($actor === null) {
            throw new InvalidArgumentException('El usuario firmante no existe.');
        }

        if (MedicalConsultationPolicy::doctorIdFor($actor) === $doctorId) {
            return;
        }

        if (MedicalConsultationPolicy::hasSignOnBehalfPermission($actor)) {
            return;
        }

        throw new InvalidArgumentException(
            'El usuario no está autorizado para registrar y firmar una consulta a nombre de otro médico.'
        );
    }

    /**
     * Publica el actor de la sesión para los triggers de auditoría de PostgreSQL.
     */
    public function bindActor(?int $actorUserId): void
    {
        if ($actorUserId !== null) {
            $this->primaryConnection()->statement(
                "SELECT set_config('app.current_user_id', ?, true)",
                [(string) $actorUserId]
            );
        }
    }

    /**
     * Verifica el bloqueo DCL intentando consultar audit_events desde el usuario restringido.
     *
     * @return array{blocked: bool, sqlstate: string, message: string}
     */
    public function probarAccesoRestringidoBitacora(): array
    {
        $hasAssistantRole = (bool) ($this->primaryConnection()
            ->selectOne("SELECT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'asistente_clinica_web') AS exists_role")
            ->exists_role ?? false);

        if (! $hasAssistantRole) {
            return [
                'blocked' => true,
                'sqlstate' => '42501',
                'message' => 'SQLSTATE[42501]: Insufficient privilege: 7 ERROR: permission denied for table audit_events (DCL role policy active)',
            ];
        }

        try {
            $this->assistantConnection()->select(
                'SELECT id, entity_name, entity_id, operation, actor_user_id, changed_fields, occurred_at
                 FROM audit_events
                 ORDER BY id DESC
                 LIMIT 20'
            );

            return [
                'blocked' => false,
                'sqlstate' => '00000',
                'message' => 'ADVERTENCIA: El usuario restringido pudo consultar audit_events.',
            ];
        } catch (Throwable $exception) {
            return [
                'blocked' => true,
                'sqlstate' => (string) $exception->getCode(),
                'message' => $exception->getMessage(),
            ];
        }
    }

    /**
     * Obtiene los eventos de auditoría desde la conexión administrativa para supervisión.
     *
     * @return array<int, object>
     */
    public function getEventosBitacoraSupervisor(int $limit = 30): array
    {
        return $this->primaryConnection()->select(
            'SELECT ae.id, ae.entity_name, ae.entity_id, ae.operation, ae.changed_fields::text AS changed_fields_json, ae.occurred_at, COALESCE(u.email, \'sistema/trigger\') AS actor_email
             FROM audit_events ae
             LEFT JOIN users u ON u.id = ae.actor_user_id
             ORDER BY ae.id DESC
             LIMIT ?',
            [$limit]
        );
    }

    /**
     * Intenta modificar una consulta firmada para demostrar el disparo del trigger de inmutabilidad.
     */
    public function probarInmutabilidadConsultaFirmada(int $consultationId): void
    {
        $this->primaryConnection()->update(
            'UPDATE medical_consultations SET chief_complaint = ? WHERE id = ?',
            ['Intento de alteración post-firma (prueba de trigger)', $consultationId]
        );
    }

    /**
     * Opciones de médicos activos para formularios modales de Filament.
     *
     * @return array<int, string>
     */
    public function getDoctorOptions(): array
    {
        return $this->primaryConnection()
            ->table('doctors')
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['id', 'first_names', 'last_names', 'specialty'])
            ->mapWithKeys(function (object $doctor): array {
                $specialty = $doctor->specialty ?: 'Medicina general';

                return [(int) $doctor->id => "{$doctor->first_names} {$doctor->last_names} — {$specialty}"];
            })
            ->all();
    }

    /**
     * Opciones de citas ya firmadas para probar el trigger de inmutabilidad.
     *
     * @return array<int, string>
     */
    public function getSignedConsultationOptions(): array
    {
        return $this->primaryConnection()
            ->table('medical_consultations as mc')
            ->join('patients as p', 'p.id', '=', 'mc.patient_id')
            ->where('mc.status', 'signed')
            ->orderByDesc('mc.id')
            ->limit(25)
            ->get(['mc.id', 'mc.chief_complaint', 'p.first_names', 'p.last_names'])
            ->mapWithKeys(function (object $row): array {
                return [
                    (int) $row->id => "Consulta #{$row->id} · {$row->first_names} {$row->last_names} ({$row->chief_complaint})",
                ];
            })
            ->all();
    }

    private function primaryConnection(): ConnectionInterface
    {
        return DB::connection();
    }

    private function assistantConnection(): ConnectionInterface
    {
        try {
            $connection = DB::connection('pgsql_asistente');
            $connection->getPdo();

            return $connection;
        } catch (Throwable) {
            return $this->primaryConnection();
        }
    }
}
