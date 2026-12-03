<?php

declare(strict_types=1);

namespace Walter\Cobros\Facades;

use Illuminate\Support\Facades\Facade;
use Walter\Cobros\CobrosManager;

/**
 * Acceso corto al gestor de drivers de cobro.
 *
 * @method static \Walter\Cobros\Contracts\Gateway driver(string|null $driver = null)
 * @method static \Walter\Cobros\CobrosManager extend(string $driver, \Closure $factory)
 * @method static string getDefaultDriver()
 * @method static string driverNameFor(int|null $tenantId)
 *
 * @see CobrosManager
 */
final class Cobros extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'cobros';
    }
}
