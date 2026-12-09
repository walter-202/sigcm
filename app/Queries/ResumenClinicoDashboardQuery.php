<?php

declare(strict_types=1);

namespace App\Queries;

use App\Support\Sites\SiteDashboardScope;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * KPIs del escritorio clínico y valorización de actividad por sede con cursor PL/pgSQL.
 */
final class ResumenClinicoDashboardQuery
{
    public function __construct(private readonly SiteDashboardScope $siteScope) {}

    /**
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $primary = DB::connection();

        $medicosCount = (int) $this->siteScope->apply(
            $primary->table('doctors')
                ->join('doctor_site', 'doctor_site.doctor_id', '=', 'doctors.id')
                ->where('doctors.is_active', true),
            'doctor_site.site_id',
        )->distinct()->count('doctors.id');

        // Los expedientes son del paciente y la historia clínica es compartida entre sedes.
        $expedientesCount = (int) $this->assistantConnection()
            ->table('vw_expedientes_episodios_resumen')
            ->count();

        $auditCount = $this->siteScope->isFiltered()
            ? (int) $this->siteScope->apply(
                $primary->table('audit_events as ae')
                    ->join('appointments as a', static function ($join): void {
                        $join->on('a.id', '=', 'ae.entity_id')
                            ->where('ae.entity_name', '=', 'appointments');
                    }),
                'a.site_id',
            )->count()
            : (int) $primary->table('audit_events')->count();

        $cursor = $this->valorizarActividadClinicaCursor();

        $privRow = $primary->selectOne(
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
            'audit_events_scoped' => $this->siteScope->isFiltered(),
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
     * Ejecuta el cursor explícito para valorizar la actividad clínica (o SQL acotado por sede).
     *
     * @return array{consultas_firmadas: int, citas_activas: int, horas_agenda: string}
     */
    public function valorizarActividadClinicaCursor(): array
    {
        $primary = DB::connection();

        if (! $this->siteScope->isFiltered()) {
            $row = $primary->selectOne('CALL sp_valorizar_actividad_clinica(NULL, NULL, NULL)');

            return [
                'consultas_firmadas' => (int) ($row->p_total_consultas_firmadas ?? 0),
                'citas_activas' => (int) ($row->p_total_citas_activas ?? 0),
                'horas_agenda' => number_format((float) ($row->p_total_horas_agenda ?? 0), 2, '.', ''),
            ];
        }

        $citas = $this->siteScope->apply(
            $primary->table('appointments'),
        )->selectRaw(
            "COUNT(*) FILTER (WHERE status IN ('pending','confirmed','checked_in')) AS citas_activas,
             COALESCE(SUM(EXTRACT(EPOCH FROM (ends_at - starts_at)) / 3600.0) FILTER (WHERE status <> 'cancelled'), 0) AS horas_agenda"
        )->first();

        $consultas = $this->siteScope->apply(
            $primary->table('medical_consultations as mc')
                ->join('appointments as a', 'a.id', '=', 'mc.appointment_id')
                ->where('mc.status', 'signed'),
            'a.site_id',
        )->count('mc.id');

        return [
            'consultas_firmadas' => (int) $consultas,
            'citas_activas' => (int) ($citas->citas_activas ?? 0),
            'horas_agenda' => number_format((float) ($citas->horas_agenda ?? 0), 2, '.', ''),
        ];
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
