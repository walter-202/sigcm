<?php

declare(strict_types=1);

namespace App\Notifications\Cobros;

use Illuminate\Notifications\Notification;
use Walter\Cobros\Models\Payment;

/**
 * Resultado de la verificación de un pago, para quien lo registró.
 *
 * Se envía por la campana del panel (`database`), no por correo: recepción está
 * trabajando en el sistema y necesita verlo al volver a su sesión.
 */
final class PaymentVerificationResultNotification extends Notification
{
    public const string VERIFIED = 'verified';

    public const string REJECTED = 'rejected';

    public function __construct(
        private readonly Payment $payment,
        private readonly string $result,
        private readonly ?string $reason = null,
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
        $verified = $this->result === self::VERIFIED;

        return [
            'icon' => $verified ? 'heroicon-o-check-circle' : 'heroicon-o-x-circle',
            'title' => __($verified ? 'caja.notifications.verified_title' : 'caja.notifications.rejected_title'),
            'body' => __($verified ? 'caja.notifications.verified_body' : 'caja.notifications.rejected_body', [
                'amount' => $this->payment->amount?->format() ?? '',
                'reference' => (string) ($this->payment->getAttribute('reference') ?? $this->payment->public_id),
                'reason' => (string) $this->reason,
            ]),
            'payment_id' => $this->payment->getKey(),
            'charge_id' => $this->payment->getAttribute('charge_id'),
            'site_id' => $this->payment->getAttribute('site_id'),
            'type' => 'cobros.payment.'.$this->result,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return $this->toArray($notifiable);
    }
}
