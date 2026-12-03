<?php

declare(strict_types=1);

namespace Walter\Cobros\Enums;

/**
 * Método con el que se cobra.
 */
enum PaymentMethod: string
{
    case Cash = 'cash';
    case Qr = 'qr';
    case Transfer = 'transfer';
    case Card = 'card';
    case Other = 'other';

    /**
     * Los métodos que no son efectivo exigen referencia única por sede para no
     * registrar dos veces el mismo comprobante.
     */
    public function requiresReference(): bool
    {
        return $this !== self::Cash;
    }
}
