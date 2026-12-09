<?php

declare(strict_types=1);

namespace App\Actions\Clinical;

use Illuminate\Support\Facades\DB;

/**
 * Sustituye una receta emitida conservando trazabilidad mediante `sp_sustituir_receta_segura`.
 */
final class SustituirReceta
{
    public function handle(int $oldPrescriptionId, ?int $actorUserId = null, ?string $notes = null): int
    {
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
    }
}
