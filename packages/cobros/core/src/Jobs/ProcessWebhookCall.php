<?php

declare(strict_types=1);

namespace Walter\Cobros\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Walter\Cobros\CobrosServiceProvider;
use Walter\Cobros\Models\Payment;
use Walter\Cobros\Models\WebhookCall;
use Walter\Cobros\Support\ChargeFlow;

/**
 * Procesa un aviso: consulta el estado real y lo aplica.
 *
 * Corre igual con `QUEUE_CONNECTION=sync` (decisión de producción). Si el aviso
 * no trae identificador externo no hace nada: nunca asume un pago.
 */
final class ProcessWebhookCall implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use SerializesModels;

    public int $tries = 3;

    public function __construct(public readonly int $webhookCallId) {}

    public function handle(ChargeFlow $flow): void
    {
        $raw = DB::table('cobros_webhook_calls')->where('id', $this->webhookCallId)->first();
        // Sin el scope de tenant: el job corre en consola, donde no hay sede
        // actual, y con el scope no encontraría el aviso que sí existe.
        $call = WebhookCall::query()->withoutGlobalScopes()->find($this->webhookCallId);

        if (! $call instanceof WebhookCall || $call->external_id === null) {
            $call?->forceFill([
                'process_attempts' => ((int) $call->process_attempts) + 1,
                'processed_at' => now(),
                'error' => $call->error ?? 'Aviso sin identificador externo: se ignora.',
            ])->save();

            return;
        }

        /** @var class-string<Payment> $paymentModel */
        $paymentModel = CobrosServiceProvider::paymentModel();

        /** @var Payment|null $payment */
        $payment = $paymentModel::query()
            ->withoutGlobalScopes()
            ->where('driver', $call->driver)
            ->where('external_id', $call->external_id)
            ->first();

        if (! $payment instanceof Payment) {
            $call->forceFill([
                'process_attempts' => ((int) $call->process_attempts) + 1,
                'processed_at' => now(),
                'error' => 'No se encontró un pago local para el aviso.',
            ])->save();

            return;
        }

        $flow->poll($payment);

        $call->forceFill([
            'payment_id' => $payment->getKey(),
            'process_attempts' => ((int) $call->process_attempts) + 1,
            'processed_at' => now(),
        ])->save();
    }
}
