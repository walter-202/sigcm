<?php

declare(strict_types=1);

namespace App\Actions\Clinical;

use App\Contracts\ClinicalNotifier;
use App\Models\ClinicalOrder;
use App\Models\DiagnosticReport;
use App\Models\DiagnosticResultItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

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
            $current = ClinicalOrder::query()->lockForUpdate()->findOrFail($order->id);
            if ($current->status === 'cancelled' || $current->status !== $order->status) {
                throw ValidationException::withMessages(['clinical_order_id' => __('consents.errors.order_changed')]);
            }
            if ($current->status !== 'completed' && $current->requiresConsent() && ! $current->hasCurrentConsent()) {
                throw ValidationException::withMessages(['clinical_order_id' => __('consents.errors.required')]);
            }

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

            $current->update(['status' => 'completed']);

            return $report;
        });

        $order->refresh();
        rescue(fn () => app(ClinicalNotifier::class)->diagnosticReportRegistered($report));

        return $report;
    }
}
