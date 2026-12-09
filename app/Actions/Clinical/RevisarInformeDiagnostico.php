<?php

declare(strict_types=1);

namespace App\Actions\Clinical;

use App\Models\DiagnosticReport;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Registra la revisión médica de un informe diagnóstico recibido.
 */
final class RevisarInformeDiagnostico
{
    public function handle(
        DiagnosticReport $report,
        int $reviewerUserId,
        ?string $interpretation = null,
    ): DiagnosticReport {
        $status = (string) $report->getAttribute('status');
        if (! in_array($status, ['received', 'reviewed'], true)) {
            throw new InvalidArgumentException("El informe #{$report->id} no admite revisión en estado {$status}.");
        }

        return DB::transaction(static function () use ($report, $reviewerUserId, $interpretation): DiagnosticReport {
            DB::statement("SELECT set_config('app.current_user_id', ?, true)", [(string) $reviewerUserId]);

            $locked = DiagnosticReport::query()->whereKey($report->id)->lockForUpdate()->firstOrFail();
            $locked->update([
                'status' => 'reviewed',
                'reviewed_by_user_id' => $reviewerUserId,
                'reviewed_at' => now(),
                'interpretation' => filled($interpretation)
                    ? $interpretation
                    : $locked->getAttribute('interpretation'),
            ]);

            return $locked->refresh();
        });
    }
}
