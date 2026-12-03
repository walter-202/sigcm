<?php

declare(strict_types=1);

namespace App\Listeners\Cobros;

use App\Events\Cobros\PaymentPendingVerification;
use App\Models\UserSiteNotificationRecipient;
use Illuminate\Notifications\Notification;
use Walter\Cobros\Enums\PaymentMethod;
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Models\Payment;

/**
 * Avisa a quien puede verificar cuando entra una transferencia por verificar.
 *
 * Recepción registra el pago, pero el dinero no está confirmado hasta que un
 * administrador de sede (o `super_admin`) lo aprueba. En vez de que alguien
 * descubra la pestaña «Por verificar», la notificación llega a su campana.
 *
 * Es notificación **en la base de datos** (`->database()`), para que quede en
 * la campana del panel aunque nadie esté conectado en ese momento.
 */
final class NotifyPaymentPendingVerification
{
    public const string NOTIFICATION_TYPE = 'cobros.payment.pending_verification';

    public function handle(PaymentPendingVerification $event): void
    {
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

        $recipients = UserSiteNotificationRecipient::verifiersFor((int) $siteId);

        foreach ($recipients as $recipient) {
            $recipient->notify(new class($payment, (int) $siteId) extends Notification
            {
                public function __construct(
                    private readonly Payment $payment,
                    private readonly int $siteId,
                ) {}

                /**
                 * @return list<string>
                 */
                public function via(object $notifiable): array
                {
                    return ['database'];
                }

                /**
                 * @return array<string, mixed>
                 */
                public function toArray(object $notifiable): array
                {
                    return [
                        'icon' => 'heroicon-o-banknotes',
                        'title' => __('caja.notifications.pending_title'),
                        'body' => __('caja.notifications.pending_body', [
                            'amount' => $this->payment->amount?->format() ?? '',
                            'reference' => (string) ($this->payment->getAttribute('reference') ?? $this->payment->public_id),
                        ]),
                        'payment_id' => $this->payment->getKey(),
                        'charge_id' => $this->payment->getAttribute('charge_id'),
                        'site_id' => $this->siteId,
                        'type' => NotifyPaymentPendingVerification::NOTIFICATION_TYPE,
                    ];
                }

                /**
                 * @return array<string,mixed>
                 */
                public function toDatabase(object $notifiable): array
                {
                    return $this->toArray($notifiable);
                }
            });
        }
    }
}
