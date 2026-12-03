<?php

declare(strict_types=1);

namespace App\Notifications\Cobros;

use App\Support\Cobros\PaymentNotificationFactory;
use Illuminate\Notifications\Notification;
use Walter\Cobros\Models\Payment;

/**
 * Resultado de la verificación de un pago, para quien lo registró.
 *
 * La clase es **nombrada** (antes era anónima dentro del listener): así el
 * registro de la base tiene un tipo legible y serializable, y el aviso se arma
 * con el constructor de Filament para que la campana lo muestre.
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
        return $this->filamentNotification()->getDatabaseMessage();
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return $this->filamentNotification()->getDatabaseMessage();
    }

    private function filamentNotification(): \Filament\Notifications\Notification
    {
        return PaymentNotificationFactory::verificationResult(
            $this->payment,
            $this->result === self::VERIFIED,
            $this->reason,
        );
    }
}
