<?php

declare(strict_types=1);

namespace Walter\Cobros\Support;

use Walter\Cobros\Contracts\Gateway;
use Walter\Cobros\Data\GatewayContext;
use Walter\Cobros\Exceptions\InvalidCredentials;
use Walter\Cobros\Models\Credential;

/**
 * Entrega el material de credenciales al driver, ya descifrado.
 *
 * El contexto se construye en memoria y no se registra en ningún log. Si faltan
 * credenciales, el driver recibe un arreglo vacío y `assertComplete()` lanza
 * `InvalidCredentials` con las claves que faltan (nunca los valores).
 */
final class CredentialStore
{
    public function contextFor(string $driver, ?int $tenantId, string $environment = 'production'): GatewayContext
    {
        $credential = $this->credential($driver, $tenantId, $environment);

        if (! $credential instanceof Credential) {
            return new GatewayContext(
                tenantId: $tenantId,
                environment: $environment,
            );
        }

        /** @var array<string, mixed> $payload */
        $payload = (array) $credential->getAttribute('payload');

        /** @var array<string, mixed> $public */
        $public = (array) $credential->getAttribute('public_config');

        return new GatewayContext(
            tenantId: $tenantId,
            environment: $environment,
            credentials: $payload,
            options: $public,
        );
    }

    /**
     * Comprueba que el contexto tiene las claves que el driver exige.
     *
     * @throws InvalidCredentials
     */
    public function assertComplete(Gateway $gateway, GatewayContext $context): void
    {
        $missing = [];

        foreach ($gateway->credentialSchema() as $key => $definition) {
            $value = $context->credentials[$key] ?? ($definition['secret'] ?? false ? null : ($context->options[$key] ?? null));

            if (($definition['required'] ?? false) && blank($value)) {
                $missing[] = $key;
            }
        }

        if ($missing !== []) {
            throw InvalidCredentials::missing($gateway->name(), $missing);
        }
    }

    private function credential(string $driver, ?int $tenantId, string $environment): ?Credential
    {
        $column = (string) config('cobros.tenant.column', 'site_id');

        $query = Credential::query()
            ->withoutGlobalScope('cobros_tenant')
            ->where('driver', $driver)
            ->where('environment', $environment)
            ->where('is_active', true);

        if ($tenantId === null) {
            $query->whereNull($column);
        } else {
            $query->where($column, $tenantId);
        }

        return $query->first();
    }
}
