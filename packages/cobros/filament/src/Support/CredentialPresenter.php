<?php

declare(strict_types=1);

namespace Walter\Cobros\Filament\Support;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Str;
use Walter\Cobros\Contracts\Gateway;
use Walter\Cobros\Facades\Cobros;
use Walter\Cobros\Models\Credential;

/**
 * Acceso de la UI a las credenciales del banco.
 *
 * Regla de oro: el payload descifrado **nunca** sale de esta clase hacia una
 * vista, un componente Livewire o un log. La UI solo ve la huella pública, la
 * máscara de cuenta y los metadatos del esquema (`label`, `secret`, `hint`).
 */
final class CredentialPresenter
{
    /**
     * Esquema de campos que declara el driver, ya ordenado.
     *
     * @return array<string, array{label: string, required: bool, secret: bool, hint?: string}>
     */
    public static function schema(string $driver): array
    {
        try {
            return self::gateway($driver)?->credentialSchema() ?? [];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Nombres de los campos secretos del driver.
     *
     * @return list<string>
     */
    public static function secretKeys(string $driver): array
    {
        return array_keys(array_filter(
            self::schema($driver),
            static fn (array $definition): bool => (bool) ($definition['secret'] ?? false),
        ));
    }

    /**
     * Claves que ya tienen valor guardado, sin exponerlo.
     *
     * @return list<string>
     */
    public static function filledKeys(Credential $credential): array
    {
        try {
            /** @var array<string, mixed> $payload */
            $payload = (array) $credential->getAttribute('payload');
        } catch (DecryptException) {
            // APP_KEY cambió o el registro está corrupto: la UI debe poder
            // reemplazar la credencial sin mostrar nada.
            return [];
        }

        return array_keys(array_filter(
            $payload,
            static fn (mixed $value): bool => filled($value),
        ));
    }

    /**
     * Últimos cuatro caracteres de la cuenta de abono, si se conoce.
     */
    public static function accountMask(?Credential $credential): ?string
    {
        if (! $credential instanceof Credential) {
            return null;
        }

        /** @var array<string, mixed> $public */
        $public = (array) $credential->getAttribute('public_config');
        $masked = $public['account_masked'] ?? null;

        if (is_string($masked) && $masked !== '') {
            return $masked;
        }

        /** @var array<string, mixed> $payload */
        $payload = (array) $credential->getAttribute('payload');
        $account = $payload['account_credit'] ?? null;

        return is_string($account) && $account !== ''
            ? self::maskAccount($account)
            : null;
    }

    /**
     * Máscara de una cuenta: solo los últimos cuatro dígitos.
     */
    public static function maskAccount(string $account): string
    {
        $digits = preg_replace('/\D/', '', $account) ?? '';

        return $digits === ''
            ? '••••'
            : '••••'.Str::substr($digits, -4);
    }

    /**
     * Huella corta (12 caracteres) para mostrar sin revelar el material.
     */
    public static function shortFingerprint(?string $fingerprint): string
    {
        return blank($fingerprint) ? '—' : Str::substr((string) $fingerprint, 0, 12);
    }

    /**
     * ¿El driver está registrado y expone esquema?
     */
    public static function driverIsKnown(string $driver): bool
    {
        return self::gateway($driver) !== null;
    }

    /**
     * Entorno legible de la credencial.
     */
    public static function environmentLabel(string $environment): string
    {
        $key = "cobros-filament::credentials.environments.{$environment}";

        return trans()->has($key) ? (string) __($key) : $environment;
    }

    private static function gateway(string $driver): ?Gateway
    {
        try {
            return Cobros::driver($driver);
        } catch (\Throwable) {
            return null;
        }
    }
}
