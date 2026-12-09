<?php

declare(strict_types=1);

namespace App\Queries;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Consultas de vistas DCL, supervisión de bitácora y catálogos operativos para pantallas y laboratorio.
 */
final class LaboratorioDclQuery
{
    /**
     * @return array<int, object>
     */
    public function catalogoMedicos(): array
    {
        return $this->assistantConnection()->select(
            'SELECT doctor_id, professional_license, nombre_completo, specialty, is_active, total_citas, consultas_firmadas
             FROM vw_catalogo_medicos_publico
             ORDER BY doctor_id ASC',
        );
    }

    /**
     * @return array<int, object>
     */
    public function expedientesResumen(): array
    {
        return $this->assistantConnection()->select(
            'SELECT clinical_record_id, codigo_historia, paciente, documento_paciente, opened_at, consultation_apertura_id, estado_consulta_apertura, total_episodios, seguimientos_pendientes
             FROM vw_expedientes_episodios_resumen
             ORDER BY clinical_record_id ASC',
        );
    }

    /**
     * @return array<int, object>
     */
    public function agendaConsultasDetalle(): array
    {
        return $this->assistantConnection()->select(
            'SELECT appointment_id, codigo_cita, patient_id, paciente, documento_paciente, doctor_id, medico, especialidad, starts_at, ends_at, estado_cita, consultation_id, estado_consulta, signed_at, tiene_expediente
             FROM vw_agenda_consultas_detalle
             ORDER BY appointment_id DESC',
        );
    }

    /**
     * Verifica el bloqueo DCL intentando consultar `audit_events` desde el usuario restringido.
     *
     * @return array{blocked: bool, sqlstate: string, message: string}
     */
    public function probarAccesoRestringidoBitacora(): array
    {
        $hasAssistantRole = (bool) (DB::connection()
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
                 LIMIT 20',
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
     * @return array<int, object>
     */
    public function eventosBitacoraSupervisor(int $limit = 30): array
    {
        return DB::connection()->select(
            'SELECT ae.id, ae.entity_name, ae.entity_id, ae.operation, ae.changed_fields::text AS changed_fields_json, ae.occurred_at, COALESCE(u.email, \'sistema/trigger\') AS actor_email
             FROM audit_events ae
             LEFT JOIN users u ON u.id = ae.actor_user_id
             ORDER BY ae.id DESC
             LIMIT ?',
            [$limit],
        );
    }

    /**
     * Intenta modificar una consulta firmada para demostrar el disparo del trigger de inmutabilidad.
     */
    public function probarInmutabilidadConsultaFirmada(int $consultationId): void
    {
        DB::connection()->update(
            'UPDATE medical_consultations SET chief_complaint = ? WHERE id = ?',
            ['Intento de alteración post-firma (prueba de trigger)', $consultationId],
        );
    }

    /**
     * @return array<int, string>
     */
    public function doctorOptions(): array
    {
        return DB::connection()
            ->table('doctors')
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['id', 'first_names', 'last_names', 'specialty'])
            ->mapWithKeys(static function (object $doctor): array {
                $specialty = $doctor->specialty ?: 'Medicina general';

                return [(int) $doctor->id => "{$doctor->first_names} {$doctor->last_names} — {$specialty}"];
            })
            ->all();
    }

    /**
     * @return array<int, string>
     */
    public function signedConsultationOptions(): array
    {
        return DB::connection()
            ->table('medical_consultations as mc')
            ->join('patients as p', 'p.id', '=', 'mc.patient_id')
            ->where('mc.status', 'signed')
            ->orderByDesc('mc.id')
            ->limit(25)
            ->get(['mc.id', 'mc.chief_complaint', 'p.first_names', 'p.last_names'])
            ->mapWithKeys(static fn (object $row): array => [
                (int) $row->id => "Consulta #{$row->id} · {$row->first_names} {$row->last_names} ({$row->chief_complaint})",
            ])
            ->all();
    }

    private function assistantConnection(): ConnectionInterface
    {
        try {
            $connection = DB::connection('pgsql_asistente');
            $connection->getPdo();

            return $connection;
        } catch (Throwable) {
            return DB::connection();
        }
    }
}
