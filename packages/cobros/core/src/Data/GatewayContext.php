<?php

declare(strict_types=1);

namespace Walter\Cobros\Data;

/**
 * Contexto de una llamada a un driver: tenant, ambiente y credenciales.
 *
 * El arreglo `credentials` llega ya descifrado por la aplicación; nunca se
 * serializa en logs ni se persiste desde el paquete.
 */
final readonly class GatewayContext
{
    /**
     * @param  array<string, mixed>  $credentials  Material secreto descifrado.
     * @param  array<string, mixed>  $options  Opciones no secretas del driver.
     */
    public function __construct(
        public ?int $tenantId = null,
        public string $environment = 'production',
        public array $credentials = [],
        public array $options = [],
    ) {}

    public function isProduction(): bool
    {
        return $this->environment === 'production';
    }

    /**
     * Clave estable para logs, sin material secreto.
     */
    public function fingerprint(): string
    {
        return sprintf('tenant:%s env:%s', $this->tenantId ?? 'global', $this->environment);
    }
}
