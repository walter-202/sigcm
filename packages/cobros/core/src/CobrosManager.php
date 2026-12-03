<?php

declare(strict_types=1);

namespace Walter\Cobros;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Manager;
use InvalidArgumentException;
use Walter\Cobros\Contracts\Gateway;

/**
 * Resuelve drivers de cobro por nombre.
 *
 * Cada driver se registra con `extend('nombre', fn () => ...)` o con
 * `Cobros::extend()`; los que llegan como clase implementan `Gateway` y se
 * resuelven por el contenedor.
 */
class CobrosManager extends Manager
{
    /**
     * @param  array<string, mixed>  $settings
     */
    public function __construct(
        Container $container,
        private readonly array $settings = [],
    ) {
        parent::__construct($container);
    }

    /**
     * Nombre del driver por defecto de la aplicación.
     */
    public function getDefaultDriver(): string
    {
        /** @var string $default */
        $default = $this->settings['default'] ?? 'fake';

        return $default;
    }

    public function driver($driver = null): Gateway
    {
        /** @var Gateway $gateway */
        $gateway = parent::driver($driver);

        return $gateway;
    }

    /**
     * Registra un driver con una factory.
     *
     * Se llama `register` y no `extend` porque `Illuminate\Support\Manager` ya
     * declara `extend()` con otra firma; aquí se conserva la semántica de
     * Cashier (`Cobros::extend(...)` es equivalente a `register(...)`).
     *
     * @param  Closure(): Gateway  $factory
     */
    public function register(string $driver, Closure $factory): static
    {
        $this->customCreators[$driver] = static fn (): Gateway => $factory();

        return $this;
    }

    /**
     * Alias de {@see register()} con el nombre que usa la documentación.
     *
     * @param  Closure(): Gateway  $factory
     */
    public function extendWith(string $driver, Closure $factory): static
    {
        return $this->register($driver, $factory);
    }

    protected function createDriver($driver): Gateway
    {
        $gateway = parent::createDriver($driver);

        if (! $gateway instanceof Gateway) {
            throw new InvalidArgumentException("El driver [{$driver}] no implementa ".Gateway::class.'.');
        }

        return $gateway;
    }

    /**
     * Nombre del driver configurado para un tenant, con respaldo al global.
     */
    public function driverNameFor(?int $tenantId): string
    {
        /** @var array<string, string> $perTenant */
        $perTenant = (array) ($this->settings['tenants'] ?? []);

        if ($tenantId !== null && isset($perTenant[(string) $tenantId])) {
            return $perTenant[(string) $tenantId];
        }

        return $this->getDefaultDriver();
    }
}
