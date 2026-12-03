<?php

declare(strict_types=1);

namespace Walter\Cobros\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Walter\Cobros\CobrosServiceProvider;
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Models\Payment;
use Walter\Cobros\Support\ChargeFlow;

/**
 * Consulta los pagos pendientes con backoff 1, 2, 5 y 10 minutos.
 *
 * Sin `--parallel`: recorre por lotes y respeta `max_per_run`. La programación
 * cada minuto la declara la app (`routes/console.php`), para no pisar sus
 * propias entradas.
 */
final class PollChargesCommand extends Command
{
    protected $signature = 'cobros:poll
        {--limit= : Máximo de pagos a procesar en esta corrida}
        {--dry-run : Lista los pagos que se consultarían, sin llamar al banco}';

    protected $description = 'Consulta el estado de los pagos QR pendientes';

    public function handle(ChargeFlow $flow): int
    {
        /** @var list<int> $backoff */
        $backoff = (array) config('cobros.polling.backoff_minutes', [1, 2, 5, 10]);
        $batchSize = (int) config('cobros.polling.batch_size', 50);
        $maxPerRun = (int) ($this->option('limit') ?? config('cobros.polling.max_per_run', 500));
        $maxAttempts = (int) config('cobros.polling.max_attempts', 10);

        /** @var class-string<Payment> $paymentModel */
        $paymentModel = CobrosServiceProvider::paymentModel();

        $processed = 0;
        $paid = 0;

        $query = $paymentModel::query()
            ->where('status', PaymentStatus::Processing->value)
            ->where('method', 'qr')
            ->whereNotNull('external_id')
            ->where('poll_attempts', '<', $maxAttempts)
            ->orderBy('last_polled_at')
            ->orderBy('id');

        if ($this->option('dry-run')) {
            $this->info("Pagos a consultar: {$query->count()} (lote {$batchSize}, tope {$maxPerRun}).");

            return self::SUCCESS;
        }

        $query->chunkById($batchSize, function ($payments) use ($flow, $backoff, &$processed, &$paid, $maxPerRun): bool {
            foreach ($payments as $payment) {
                if ($processed >= $maxPerRun) {
                    return false;
                }

                if (! $this->isDue($payment, $backoff)) {
                    continue;
                }

                $flow->poll($payment);
                $processed++;

                if ($payment->refresh()->isCompleted()) {
                    $paid++;
                }
            }

            return true;
        });

        $this->info("Pagos consultados: {$processed} (completados: {$paid}).");

        return self::SUCCESS;
    }

    /**
     * @param  list<int>  $backoff
     */
    private function isDue(Payment $payment, array $backoff): bool
    {
        $attempts = (int) $payment->poll_attempts;
        $index = min($attempts, count($backoff) - 1);
        $minutes = (int) ($backoff[$index] ?? 1);

        $reference = $payment->last_polled_at ?? $payment->created_at;

        return $reference === null || Carbon::now()->greaterThanOrEqualTo($reference->copy()->addMinutes($minutes));
    }
}
