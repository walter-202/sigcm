<?php

declare(strict_types=1);

namespace App\Listeners\Cobros;

use App\Models\CashSession;
use Walter\Cobros\Enums\PaymentMethod;
use Walter\Cobros\Events\PaymentCompleted;
use Walter\Cobros\Models\Payment;

/**
 * Ata el efectivo a la caja abierta del cajero (#39 → #40).
 *
 * El pago en efectivo se registra desde la caja, así que ya trae su
 * `cash_session_id`. Este listener cubre el caso de un efectivo completado por
 * otra vía: si no tiene caja y hay una abierta, se le asigna; si no hay caja,
 * el pago no se toca (no se inventa una sesión).
 */
final class AttachPaymentToCashSession
{
    public function handle(PaymentCompleted $event): void
    {
        $payment = $event->payment;

        if (! $payment instanceof Payment) {
            return;
        }

        if ($payment->method !== PaymentMethod::Cash) {
            return;
        }

        if ($payment->getAttribute('cash_session_id') !== null) {
            return;
        }

        $userId = (int) ($payment->getAttribute('created_by_user_id') ?? auth()->id());
        $siteId = (int) $payment->getAttribute('site_id');

        $session = CashSession::openFor($userId, $siteId);

        if ($session instanceof CashSession) {
            $payment->forceFill(['cash_session_id' => $session->getKey()])->save();
        }
    }
}
