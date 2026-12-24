<?php

declare(strict_types=1);

namespace App\Listeners\Cobros;

use App\Events\Cobros\PaymentPendingVerification;
use App\Support\Cobros\PaymentNotificationFactory;
use App\Support\Cobros\PaymentVerificationRecipients;
use App\Support\Settings\SettingsReader;
use Walter\Cobros\Enums\PaymentMethod;
use Walter\Cobros\Enums\PaymentStatus;

/**
 * Avisa a quien puede verificar cuando entra una transferencia por verificar.
 *
 * Recepción registra el pago, pero el dinero no está confirmado hasta que lo
 * aprueba el administrador de la sede o el superadministrador. El aviso se
 * escribe con el formato de Filament y una acción que abre el cobro: si no, la
 * campana no lo muestra (solo pinta registros con `data->format = filament`).
 */
final class NotifyPaymentPendingVerification
{
    public const string NOTIFICATION_TYPE = 'cobros.payment.pending_verification';

    public function handle(PaymentPendingVerification $event): void
    {
        if (! app(SettingsReader::class)->databaseNotificationsEnabled()) {
            return;
        }

        $payment = $event->payment;

        // Solo lo que hay que verificar: transferencia (o voucher) pendiente.
        if ($payment->method === PaymentMethod::Cash) {
            return;
        }

        if ($payment->status !== PaymentStatus::PendingVerification) {
            return;
        }

        $siteId = $payment->getAttribute('site_id');

        if ($siteId === null) {
            return;
        }

        $recipients = PaymentVerificationRecipients::forSite((int) $siteId);

        if ($recipients === []) {
            return;
        }

        // Constructor de Filament + `sendToDatabase()`: agrega `format=filament`
        // y la acción al cobro, así la campana la pinta y se puede abrir.
        PaymentNotificationFactory::pendingVerification($payment)
            ->sendToDatabase($recipients);
    }
}
