<?php

declare(strict_types=1);

namespace App\Actions\Clinical;

use App\Models\Prescription;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Emite oficialmente una receta clínica en estado borrador.
 */
final class EmitirReceta
{
    public function handle(Prescription $prescription, ?int $actorUserId = null): Prescription
    {
        $status = (string) $prescription->getAttribute('status');
        if ($status !== 'draft') {
            throw new InvalidArgumentException("Solo se puede emitir una receta en estado borrador (actual: {$status}).");
        }

        return DB::transaction(static function () use ($prescription, $actorUserId): Prescription {
            if ($actorUserId !== null) {
                DB::statement("SELECT set_config('app.current_user_id', ?, true)", [(string) $actorUserId]);
            }

            $locked = Prescription::query()->whereKey($prescription->id)->lockForUpdate()->firstOrFail();
            $lockedStatus = (string) $locked->getAttribute('status');

            if ($lockedStatus !== 'draft') {
                throw new InvalidArgumentException("Solo se puede emitir una receta en estado borrador (actual: {$lockedStatus}).");
            }

            $locked->update([
                'status' => 'issued',
                'issued_at' => now(),
            ]);

            return $locked->refresh();
        });
    }
}
