<?php

declare(strict_types=1);

namespace App\Services;

use App\Actions\Clinical\FirmarConsulta;
use App\Actions\Clinical\RegistrarYFirmarConsulta;
use App\Models\MedicalConsultation;
use App\Queries\LaboratorioDclQuery;
use App\Queries\ResumenClinicoDashboardQuery;
use Illuminate\Support\Facades\DB;

/**
 * Fachada de compatibilidad hacia las Actions clínicas y Queries de lectura/DCL.
 */
class SigcmDatabaseService
{
    /** @return array<string, mixed> */
    public function getDashboardSummary(): array
    {
        return app(ResumenClinicoDashboardQuery::class)->summary();
    }

    /** @return array{consultas_firmadas: int, citas_activas: int, horas_agenda: string} */
    public function valorizarActividadClinicaCursor(): array
    {
        return app(ResumenClinicoDashboardQuery::class)->valorizarActividadClinicaCursor();
    }

    /** @return array<int, object> */
    public function getCatalogoMedicos(): array
    {
        return app(LaboratorioDclQuery::class)->catalogoMedicos();
    }

    /** @return array<int, object> */
    public function getExpedientesResumen(): array
    {
        return app(LaboratorioDclQuery::class)->expedientesResumen();
    }

    /** @return array<int, object> */
    public function getAgendaConsultasDetalle(): array
    {
        return app(LaboratorioDclQuery::class)->agendaConsultasDetalle();
    }

    /**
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
        app(RegistrarYFirmarConsulta::class)->handle($data, $actorUserId);
    }

    public function firmarConsultaExistente(
        MedicalConsultation $consultation,
        ?int $actorUserId = null,
        string $episodeTitle = 'Episodio clínico ambulatorio',
        ?int $careEpisodeId = null,
    ): void {
        app(FirmarConsulta::class)->handle($consultation, $actorUserId, $episodeTitle, $careEpisodeId);
    }

    public function assertActorCanSign(MedicalConsultation $consultation, ?int $actorUserId): void
    {
        app(FirmarConsulta::class)->assertActorCanSign($consultation, $actorUserId);
    }

    public function assertActorCanRegisterForDoctor(int $doctorId, ?int $actorUserId): void
    {
        app(RegistrarYFirmarConsulta::class)->assertActorCanRegisterForDoctor($doctorId, $actorUserId);
    }

    public function bindActor(?int $actorUserId): void
    {
        if ($actorUserId !== null) {
            DB::connection()->statement(
                "SELECT set_config('app.current_user_id', ?, true)",
                [(string) $actorUserId],
            );
        }
    }

    /** @return array{blocked: bool, sqlstate: string, message: string} */
    public function probarAccesoRestringidoBitacora(): array
    {
        return app(LaboratorioDclQuery::class)->probarAccesoRestringidoBitacora();
    }

    /** @return array<int, object> */
    public function getEventosBitacoraSupervisor(int $limit = 30): array
    {
        return app(LaboratorioDclQuery::class)->eventosBitacoraSupervisor($limit);
    }

    public function probarInmutabilidadConsultaFirmada(int $consultationId): void
    {
        app(LaboratorioDclQuery::class)->probarInmutabilidadConsultaFirmada($consultationId);
    }

    /** @return array<int, string> */
    public function getDoctorOptions(): array
    {
        return app(LaboratorioDclQuery::class)->doctorOptions();
    }

    /** @return array<int, string> */
    public function getSignedConsultationOptions(): array
    {
        return app(LaboratorioDclQuery::class)->signedConsultationOptions();
    }
}
