<?php

declare(strict_types=1);

namespace Walter\WhatsApp\Support;

/**
 * Normaliza números de teléfono para WhatsApp Cloud API (solo dígitos en formato internacional).
 *
 * Para Bolivia (código por defecto 591), un celular local de 8 dígitos que inicia en 6 o 7
 * (p. ej. "7012-3456" o "69876543") se normaliza automáticamente a "59170123456".
 */
final class PhoneNormalizer
{
    public static function normalize(string $phone, ?string $defaultCountryCode = null): ?string
    {
        $digits = preg_replace('/\D+/', '', trim($phone)) ?? '';

        if ($digits === '') {
            return null;
        }

        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        $countryCode = preg_replace('/\D+/', '', (string) ($defaultCountryCode ?? config('whatsapp.default_country_code', '591'))) ?? '591';

        if ($countryCode === '591' && strlen($digits) === 8 && in_array($digits[0], ['6', '7'], true)) {
            $digits = '591'.$digits;
        } elseif ($countryCode !== '' && strlen($digits) <= 9 && ! str_starts_with($digits, $countryCode)) {
            $digits = $countryCode.$digits;
        }

        $length = strlen($digits);

        if ($length < 10 || $length > 15) {
            return null;
        }

        return $digits;
    }
}
