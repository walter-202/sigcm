<?php

declare(strict_types=1);

namespace App\Actions\Clinical;

use App\Exceptions\Domain\DomainException;
use App\Support\Audit\AuditActorSession;
use App\Support\Database\PostgresErrorTranslator;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Sustituye una receta emitida conservando trazabilidad mediante `sp_sustituir_receta_segura`.
 */
final class SustituirReceta
{
    public function __construct(private readonly PostgresErrorTranslator $translator) {}

    public function handle(int $oldPrescriptionId, ?int $actorUserId = null, ?string $notes = null): int
    {
        try {
            return DB::transaction(function () use ($oldPrescriptionId, $actorUserId, $notes): int {
                AuditActorSession::bind($actorUserId);

                $row = DB::selectOne(
                    'CALL sp_sustituir_receta_segura(
                        CAST(? AS BIGINT),
                        CAST(? AS BIGINT),
                        CAST(? AS TEXT),
                        NULL
                    )',
                    [
                        $oldPrescriptionId,
                        $actorUserId,
                        $notes,
                    ]
                );

                return (int) $row->p_new_prescription_id;
            });
        } catch (DomainException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw $this->translator->translate($exception);
        }
    }
}
