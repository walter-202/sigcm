<?php

declare(strict_types=1);

namespace App\Actions\Clinical;

use App\Models\User;
use App\Policies\MedicalConsultationPolicy;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Registra y firma atómicamente una consulta mediante `sp_registrar_y_firmar_consulta_segura`.
 */
final class RegistrarYFirmarConsulta
{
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
    public function handle(array $data, ?int $actorUserId = null): void
    {
        $appointmentId = filled($data['appointment_id'] ?? null) ? (int) $data['appointment_id'] : null;
        $careEpisodeId = filled($data['care_episode_id'] ?? null) ? (int) $data['care_episode_id'] : null;

        $this->assertActorCanRegisterForDoctor((int) $data['doctor_id'], $actorUserId);

        DB::connection()->statement(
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
            ],
        );
    }

    /**
     * Impide registrar y firmar una consulta a nombre de otro médico salvo firma delegada.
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

        if (MedicalConsultationPolicy::doctorIdFor($actor) === $doctorId
            || MedicalConsultationPolicy::hasSignOnBehalfPermission($actor)) {
            return;
        }

        throw new InvalidArgumentException(
            'El usuario no está autorizado para registrar y firmar una consulta a nombre de otro médico.',
        );
    }
}
