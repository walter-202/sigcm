<?php

declare(strict_types=1);

namespace App\Models;

use Walter\Cobros\Models\Payment as CorePayment;

/**
 * Pago de SIGCM (#39).
 *
 * Extiende el pago del core para añadir el estado `pending_verification` y los
 * campos de verificación que la aplicación necesita, sin modificar el paquete.
 */
class Payment extends CorePayment
{
    public const string STATUS_PENDING_VERIFICATION = 'pending_verification';

    public const string STATUS_COMPLETED = 'completed';

    public const string STATUS_REJECTED = 'rejected';

    protected $table = 'cobros_payments';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        // `status` se deja como string a propósito: el enum del core no conoce
        // `pending_verification` y la app maneja un estado más.
        return array_merge(parent::casts(), [
            'status' => 'string',
            'verified_at' => 'datetime',
        ]);
    }

    public function isPendingVerification(): bool
    {
        return (string) $this->getAttribute('status') === self::STATUS_PENDING_VERIFICATION;
    }

    public function hasReceipt(): bool
    {
        return filled($this->getAttribute('receipt_path'));
    }
}
