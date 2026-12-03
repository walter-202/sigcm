<?php

declare(strict_types=1);

namespace Walter\Cobros\Baneco\Support;

/**
 * Textos propios del driver para no exponer los del banco.
 *
 * El mensaje crudo de Baneco va al log con el código; el usuario ve estos.
 * Los textos del banco son en español por contrato de SIGCM, así que se
 * resuelven en `es` sin depender del locale activo (en pruebas puede ser `en`).
 */
final class BanecoMessages
{
    public const string QR_PREFIX = 'walter-cobros-baneco::messages.';

    public const string LOCALE = 'es';

    public static function forCode(string $bankCode): string
    {
        $key = self::QR_PREFIX.'codes.'.strtolower(trim($bankCode));

        return trans()->has($key, self::LOCALE)
            ? (string) trans($key, [], self::LOCALE)
            : (string) trans(self::QR_PREFIX.'codes.unknown', [], self::LOCALE);
    }

    public static function text(string $key): string
    {
        return (string) trans(self::QR_PREFIX.$key, [], self::LOCALE);
    }
}
