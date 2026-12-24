<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat\Support;

use Walter\Cobros\Enums\PaymentMethod;

/**
 * Mapeo de métodos de pago de `laravel-cobros` al catálogo paramétrico SIN.
 */
final class SiatPaymentMethodMap
{
    public const int EFECTIVO = 1;

    public const int TARJETA = 2;

    public const int OTROS = 5;

    public const int TRANSFERENCIA_BANCARIA = 7;

    public static function codigo(PaymentMethod $method): int
    {
        return match ($method) {
            PaymentMethod::Cash => self::EFECTIVO,
            PaymentMethod::Card => self::TARJETA,
            PaymentMethod::Transfer => self::TRANSFERENCIA_BANCARIA,
            PaymentMethod::Qr, PaymentMethod::Other => self::OTROS,
        };
    }
}
