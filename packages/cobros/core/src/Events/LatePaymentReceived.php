<?php

declare(strict_types=1);

namespace Walter\Cobros\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Models\Payment;

/**
 * Evento de dominio del módulo de cobros.
 */
final class LatePaymentReceived
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly Charge $charge,
        public readonly ?Payment $payment = null,
        public readonly ?string $reason = null,
    ) {}
}
