<?php

declare(strict_types=1);

namespace App\Actions\Clinical;

use App\Contracts\ClinicalNotifier;
use App\Models\ClinicalOrder;
use App\Models\DiagnosticReport;
use App\Models\DiagnosticResultItem;
use Illuminate\Support\Facades\DB;

/**
 * Registra el informe diagnóstico recibido y marca la orden clínica como completada.
 */
final class RegistrarResultadoOrden
{
    /**
     * @param  array<int, array{test_code?: string|null, test_name: string, value_kind?: string, result_number?: float|int|string|null, result_text?: string|null, unit_code?: string|null, reference_range?: string|null}>  $items
     */
    public function handle(
        ClinicalOrder $order,
        string $interpretation,
        array $items,
    ): DiagnosticReport {
        $report = DB::transaction(static function () use ($order, $interpretation, $items): DiagnosticReport {
            $report = DiagnosticReport::query()->create([
                'clinical_order_id' => $order->id,
                'reviewed_by_user_id' => null,
                'status' => 'received',
                'interpretation' => $interpretation,
                'issued_at' => now(),
                'reviewed_at' => null,
                'created_at' => now(),
            ]);

            foreach ($items as $item) {
                $isNumeric = ($item['value_kind'] ?? 'number') === 'number';
                DiagnosticResultItem::query()->create([
                    'diagnostic_report_id' => $report->id,
                    'test_code' => $item['test_code'] ?? null,
                    'test_name' => (string) $item['test_name'],
                    'result_number' => $isNumeric ? ($item['result_number'] ?? null) : null,
                    'result_text' => $isNumeric ? null : (string) ($item['result_text'] ?? ''),
                    'unit_code' => $item['unit_code'] ?? null,
                    'reference_range' => $item['reference_range'] ?? null,
                    'created_at' => now(),
                ]);
            }

            $order->update(['status' => 'completed']);

            return $report;
        });

        rescue(fn () => app(ClinicalNotifier::class)->diagnosticReportRegistered($report));

        return $report;
    }
}
