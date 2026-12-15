<?php

declare(strict_types=1);

namespace App\Actions\Clinical;

use App\Enums\ConsultationStatus;
use App\Exceptions\Domain\DomainException;
use App\Models\MedicalConsultation;
use App\Models\User;
use App\Policies\MedicalConsultationPolicy;
use App\Support\Audit\AuditActorSession;
use App\Support\Clinical\VitalSignEvaluator;
use App\Support\Database\PostgresErrorTranslator;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Registra y firma atómicamente una consulta mediante `sp_registrar_y_firmar_consulta_segura`.
 */
final class RegistrarYFirmarConsulta
{
    public function __construct(
        private readonly FirmarConsulta $firmarConsulta,
        private readonly SincronizarImcConsulta $sincronizarImc,
        private readonly VitalSignEvaluator $vitalEvaluator,
        private readonly PostgresErrorTranslator $translator,
    ) {}

    /**
     * @param  array{
     *     patient_id: int|string,
     *     doctor_id: int|string,
     *     appointment_id?: int|string|null,
     *     occurred_at?: mixed,
     *     chief_complaint: string,
     *     subjective?: string|null,
     *     objective?: string|null,
     *     assessment?: string|null,
     *     plan?: string|null,
     *     episode_title?: string|null,
     *     care_episode_id?: int|string|null,
     *     diagnoses?: array<array-key, array<string, mixed>>,
     *     observations?: array<array-key, array<string, mixed>>
     * }  $data
     */
    public function handle(array $data, ?int $actorUserId = null): void
    {
        $appointmentId = filled($data['appointment_id'] ?? null) ? (int) $data['appointment_id'] : null;
        $careEpisodeId = filled($data['care_episode_id'] ?? null) ? (int) $data['care_episode_id'] : null;

        $this->assertActorCanRegisterForDoctor((int) $data['doctor_id'], $actorUserId);

        if (array_key_exists('diagnoses', $data)) {
            $this->registerWithChildrenAndSign($data, $appointmentId, $careEpisodeId, $actorUserId);

            return;
        }

        try {
            DB::transaction(function () use ($data, $appointmentId, $careEpisodeId, $actorUserId): void {
                AuditActorSession::bind($actorUserId);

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
            });
        } catch (InvalidArgumentException|DomainException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw $this->translator->translate($exception);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function registerWithChildrenAndSign(array $data, ?int $appointmentId, ?int $careEpisodeId, ?int $actorUserId): void
    {
        if (blank($data['chief_complaint'] ?? null)) {
            throw new InvalidArgumentException('El motivo de consulta es obligatorio antes de firmar.');
        }

        $diagnoses = array_values(array_filter(
            is_array($data['diagnoses'] ?? null) ? $data['diagnoses'] : [],
            static fn (mixed $item): bool => is_array($item) && filled($item['diagnosis_text'] ?? null),
        ));

        $hasPrimary = collect($diagnoses)->contains(
            static fn (array $item): bool => (bool) ($item['is_primary'] ?? false),
        );

        if (! $hasPrimary) {
            throw new InvalidArgumentException((string) __('sigcm.consultation.errors.primary_diagnosis_required'));
        }

        $observations = array_values(array_filter(
            is_array($data['observations'] ?? null) ? $data['observations'] : [],
            static fn (mixed $item): bool => is_array($item) && filled($item['code'] ?? null),
        ));

        try {
            DB::transaction(function () use ($data, $appointmentId, $careEpisodeId, $actorUserId, $diagnoses, $observations): void {
                AuditActorSession::bind($actorUserId);

                $consultation = MedicalConsultation::query()->create([
                    'patient_id' => (int) $data['patient_id'],
                    'doctor_id' => (int) $data['doctor_id'],
                    'appointment_id' => $appointmentId,
                    'registered_by_user_id' => $actorUserId,
                    'occurred_at' => filled($data['occurred_at'] ?? null) ? $data['occurred_at'] : now(),
                    'status' => ConsultationStatus::Draft,
                    'chief_complaint' => trim((string) $data['chief_complaint']),
                    'subjective' => filled($data['subjective'] ?? null) ? trim((string) $data['subjective']) : null,
                    'objective' => filled($data['objective'] ?? null) ? trim((string) $data['objective']) : null,
                    'assessment' => filled($data['assessment'] ?? null) ? trim((string) $data['assessment']) : null,
                    'plan' => filled($data['plan'] ?? null) ? trim((string) $data['plan']) : null,
                ]);

                foreach ($observations as $obs) {
                    $normalizedObs = $this->vitalEvaluator->normalizeObservationPayload($obs);

                    if (($normalizedObs['code'] ?? '') === 'bmi') {
                        continue;
                    }

                    $consultation->observations()->create([
                        'code' => (string) $normalizedObs['code'],
                        'value_number' => filled($normalizedObs['value_number'] ?? null) ? $normalizedObs['value_number'] : null,
                        'value_text' => filled($normalizedObs['value_text'] ?? null) ? (string) $normalizedObs['value_text'] : null,
                        'unit_code' => filled($normalizedObs['unit_code'] ?? null) ? (string) $normalizedObs['unit_code'] : null,
                        'observed_at' => filled($normalizedObs['observed_at'] ?? null) ? $normalizedObs['observed_at'] : now(),
                        'created_at' => now(),
                    ]);
                }

                $this->sincronizarImc->handle($consultation);

                foreach ($diagnoses as $dx) {
                    $consultation->diagnoses()->create([
                        'patient_condition_id' => filled($dx['patient_condition_id'] ?? null) ? (int) $dx['patient_condition_id'] : null,
                        'code_system' => filled($dx['code_system'] ?? null) ? (string) $dx['code_system'] : 'CIE-10',
                        'code' => filled($dx['code'] ?? null) ? (string) $dx['code'] : null,
                        'diagnosis_text' => trim((string) $dx['diagnosis_text']),
                        'certainty' => filled($dx['certainty'] ?? null) ? (string) $dx['certainty'] : 'confirmed',
                        'is_primary' => (bool) ($dx['is_primary'] ?? false),
                        'created_at' => now(),
                    ]);
                }

                $episodeTitle = (string) ($data['episode_title'] ?? 'Episodio clínico ambulatorio');
                $this->firmarConsulta->handle($consultation, $actorUserId, $episodeTitle, $careEpisodeId);
            });
        } catch (InvalidArgumentException|DomainException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw $this->translator->translate($exception);
        }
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
