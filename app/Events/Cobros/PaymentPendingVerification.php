<?php

declare(strict_types=1);

namespace App\Events\Cobros;

use Illuminate\Foundation\Events\Dispatchable;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Models\Payment;

/**
 * Se registró un pago que queda **pendiente de verificación** (#39, P1-G).
 *
 * `PaymentCompleted` no sirve para esto: un pago por verificar todavía no es
 * dinero confirmado y no toca el saldo. Este evento existe para avisar a quien
 * puede aprobarlo, sin mezclarlo con el flujo contable.
 */
final class PaymentPendingVerification
{
    use Dispatchable;

    public function __construct(
        public readonly Charge $charge,
        public readonly Payment $payment,
    ) {}
}
