<?php

declare(strict_types=1);

namespace Walter\Cobros\Support;

use Illuminate\Cache\RateLimiter;
use Walter\Cobros\Exceptions\Rejected;

/**
 * Throttle de las llamadas salientes al banco, por driver + tenant.
 *
 * El objetivo no es limitar al usuario sino proteger al banco y a nosotros de
 * ráfagas: si se excede, se lanza {@see Rejected} para que el flujo lo trate
 * como un rechazo conocido y no como un error ambiguo.
 */
final class GatewayThrottle
{
    public function __construct(private readonly RateLimiter $limiter) {}

    /**
     * Consume un intento o lanza si se agotó la cuota del driver+tenant.
     */
    public function hit(string $driver, ?int $tenantId): void
    {
        $perMinute = (int) config('cobros.rate_limit.max_attempts', 60);
        $decay = (int) config('cobros.rate_limit.decay_seconds', 60);

        $key = $this->key($driver, $tenantId);

        if ($this->limiter->tooManyAttempts($key, $perMinute)) {
            throw Rejected::withReason(
                sprintf('Se superó el límite de llamadas al gateway [%s] (máximo %d por %d s).', $driver, $perMinute, $decay),
                'RATE_LIMITED',
            );
        }

        $this->limiter->hit($key, $decay);
    }

    /**
     * Intentos disponibles en la ventana actual.
     */
    public function remaining(string $driver, ?int $tenantId): int
    {
        $perMinute = (int) config('cobros.rate_limit.max_attempts', 60);

        return $this->limiter->remaining($this->key($driver, $tenantId), $perMinute);
    }

    public function clear(string $driver, ?int $tenantId): void
    {
        $this->limiter->clear($this->key($driver, $tenantId));
    }

    /**
     * Clave del limitador: driver + tenant, nunca IP.
     */
    private function key(string $driver, ?int $tenantId): string
    {
        return 'cobros:gateway:'.$driver.':'.($tenantId ?? 'global');
    }

    /**
     * Acceso al limitador de Laravel sin inyectar la fachada en los tests.
     */
    public static function make(): self
    {
        /** @var RateLimiter $limiter */
        $limiter = app(RateLimiter::class);

        return new self($limiter);
    }
}
