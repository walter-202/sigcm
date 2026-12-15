<?php

declare(strict_types=1);

namespace App\Actions\Clinical;

use App\Enums\ConsultationStatus;
use App\Exceptions\Domain\DomainException;
use App\Models\MedicalConsultation;
use App\Models\User;
use App\Policies\MedicalConsultationPolicy;
use App\Support\Audit\AuditActorSession;
use App\Support\Database\PostgresErrorTranslator;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Firma una consulta en borrador delegando la integridad al procedimiento almacenado en PostgreSQL.
 */
final class FirmarConsulta
{
    public function __construct(private readonly PostgresErrorTranslator $translator) {}

    public function handle(
        MedicalConsultation $consultation,
        ?int $actorUserId = null,
        string $episodeTitle = 'Episodio clínico ambulatorio',
        ?int $careEpisodeId = null,
    ): void {
        if ($consultation->getAttribute('status') === ConsultationStatus::Signed) {
            throw new InvalidArgumentException("La consulta #{$consultation->getKey()} ya se encuentra firmada.");
        }

        if (blank($consultation->getAttribute('chief_complaint'))) {
            throw new InvalidArgumentException('El motivo de consulta es obligatorio antes de firmar.');
        }

        if (! $consultation->diagnoses()->where('is_primary', true)->exists()) {
            throw new InvalidArgumentException((string) __('sigcm.consultation.errors.primary_diagnosis_required'));
        }

        $this->assertActorCanSign($consultation, $actorUserId);

        $title = filled(trim($episodeTitle)) ? trim($episodeTitle) : 'Episodio clínico ambulatorio';

        try {
            DB::transaction(function () use ($consultation, $actorUserId, $careEpisodeId, $title): void {
                AuditActorSession::bind($actorUserId);

                DB::connection()->statement(
                    'CALL sp_firmar_consulta_existente(
                        CAST(? AS BIGINT),
                        CAST(? AS BIGINT),
                        CAST(? AS BIGINT),
                        CAST(? AS VARCHAR)
                    )',
                    [
                        $consultation->getKey(),
                        $actorUserId,
                        $careEpisodeId,
                        $title,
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
     * Verifica en PHP la misma regla que aplica `sp_firmar_consulta_existente` en PostgreSQL.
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
                "El usuario no está autorizado para firmar la consulta #{$consultation->getKey()}: solo puede firmarla el médico tratante.",
            );
        }
    }
}
