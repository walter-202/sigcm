<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat\Support;

use Walter\Cobros\Models\Credential;
use Walter\Cobros\Siat\Data\SiatCredentials;
use Walter\Cobros\Support\CredentialStore;

/**
 * Resuelve y persiste credenciales SIAT por sede/tenant reutilizando `cobros_credentials`.
 *
 * El token delegado se almacena cifrado en `payload` y los parámetros fiscales
 * junto con CUIS/CUFD vigentes se almacenan en `public_config`.
 */
final class SiatCredentialRepository
{
    public function __construct(private readonly CredentialStore $store) {}

    public function forTenant(?int $tenantId, ?string $environment = null): SiatCredentials
    {
        $env = $this->resolveEnvironment($environment);
        $context = $this->store->contextFor(SiatCredentials::DRIVER, $tenantId, $env);

        if ($context->credentials === [] && $context->options === []) {
            return SiatCredentials::empty();
        }

        return SiatCredentials::fromArrays($context->credentials, $context->options);
    }

    public function save(
        ?int $tenantId,
        SiatCredentials $credentials,
        ?string $environment = null,
        ?int $updatedBy = null,
    ): Credential {
        $env = $this->resolveEnvironment($environment);
        $column = (string) config('cobros.tenant.column', 'site_id');

        $query = Credential::query()
            ->withoutGlobalScope('cobros_tenant')
            ->where('driver', SiatCredentials::DRIVER)
            ->where('environment', $env);

        if ($tenantId === null) {
            $query->whereNull($column);
        } else {
            $query->where($column, $tenantId);
        }

        /** @var Credential|null $record */
        $record = $query->first();

        if (! $record instanceof Credential) {
            $record = new Credential;
            $record->setAttribute($column, $tenantId);
            $record->setAttribute('driver', SiatCredentials::DRIVER);
            $record->setAttribute('environment', $env);
        }

        $record->fill([
            'payload' => $credentials->toSecretPayload(),
            'public_config' => $credentials->toPublicConfig(),
            'updated_by' => $updatedBy,
            'is_active' => true,
        ]);
        $record->save();

        return $record;
    }

    private function resolveEnvironment(?string $environment): string
    {
        $resolved = trim((string) ($environment ?? config('cobros-siat.default_environment', 'pilot')));

        return $resolved !== '' ? $resolved : 'pilot';
    }
}
