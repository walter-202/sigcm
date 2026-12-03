<?php

declare(strict_types=1);

namespace Walter\Cobros\Support;

use Stringable;

/**
 * Redacta material sensible antes de escribirlo en logs o persistirlo.
 *
 * Regla del módulo: ni cuentas, ni tokens, ni contraseñas, ni llaves terminan en
 * un log o en la columna `payload` sin cifrar. Este helper es la única vía para
 * serializar ese material.
 *
 * **Los importes no se enmascaran a propósito.** `amount`, `amount_cents`,
 * `paid_cents` y similares son el dato de negocio del cobro: sin ellos la
 * bitácora y la conciliación no sirven. Lo que sí se protege es el *payload de
 * credenciales* del banco, que es donde viajan cuentas y secretos. Si en el
 * futuro un ajuste incluye importes sensibles, se enmascara en su propio
 * serializador y no aquí.
 */
final class Redactor
{
    public const string MASK = '[redacted]';

    /**
     * Claves cuyo valor nunca se muestra (comparadas en minúsculas).
     *
     * @var list<string>
     */
    public const array SENSITIVE_KEYS = [
        'password',
        'pass',
        'secret',
        'token',
        'access_token',
        'refresh_token',
        'api_key',
        'apikey',
        'key',
        'private_key',
        'llave',
        'pin',
        'authorization',
        'auth',
        'cert',
        'certificate',
        'pfx',
        'p12',
        'crt',
        'account',
        'account_number',
        'cuenta',
        'card',
        'card_number',
        'cvv',
        'signature',
        'signing_key',
    ];

    /**
     * Redacta recursivamente cualquier estructura.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function array(array $data): array
    {
        $clean = [];

        foreach ($data as $key => $value) {
            $clean[$key] = is_string($key) && self::isSensitiveKey($key)
                ? self::MASK
                : self::value($value);
        }

        return $clean;
    }

    /**
     * Redacta un valor suelto; deja pasar escalares no sensibles.
     */
    public static function value(mixed $value): mixed
    {
        if (is_array($value)) {
            return self::array($value);
        }

        if ($value instanceof Stringable) {
            return (string) $value;
        }

        if (is_object($value)) {
            return '[object '.$value::class.']';
        }

        return $value;
    }

    /**
     * Enmascara una cuenta dejando solo los últimos cuatro caracteres.
     */
    public static function account(?string $account): string
    {
        if ($account === null || $account === '') {
            return self::MASK;
        }

        $digits = preg_replace('/\D+/', '', $account) ?? '';

        if ($digits === '') {
            return self::MASK;
        }

        $tail = substr($digits, -4);

        return str_repeat('•', max(0, strlen($digits) - 4)).$tail;
    }

    /**
     * Huella estable de material público (certificado público, usuario +
     * máscara de cuenta). Se usa para detectar rotaciones sin guardar el secreto.
     */
    public static function fingerprint(string $material): string
    {
        return hash('sha256', $material);
    }

    /**
     * Indica si el nombre de la clave es sensible.
     */
    public static function isSensitiveKey(string $key): bool
    {
        $normalized = strtolower($key);

        foreach (self::SENSITIVE_KEYS as $sensitive) {
            if (
                $normalized === $sensitive
                || str_ends_with($normalized, '_'.$sensitive)
                || str_starts_with($normalized, $sensitive.'_')
            ) {
                return true;
            }
        }

        return false;
    }
}
