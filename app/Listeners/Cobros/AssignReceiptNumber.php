<?php

declare(strict_types=1);

namespace App\Listeners\Cobros;

use App\Support\Cobros\ReceiptNumber;
use Walter\Cobros\Events\PaymentCompleted;
use Walter\Cobros\Models\Payment;

/**
 * Asigna el número de recibo cuando el pago se completa (P0-B).
 *
 * Cubre el QR (que se completa al consultar el banco) y cualquier otro flujo
 * que emita `PaymentCompleted`; el efectivo y la verificación de transferencias
 * lo asignan además en su propia transacción, para que el número siga el orden
 * de pago y no el de impresión.
 */
final class AssignReceiptNumber
{
    public function handle(PaymentCompleted $event): void
    {
        $payment = $event->payment;

        if (! $payment instanceof Payment) {
            return;
        }

        ReceiptNumber::assignIfCompleted($payment);
    }
}
