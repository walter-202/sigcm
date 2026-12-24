<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use Walter\Cobros\CobrosServiceProvider;
use Walter\Cobros\Siat\SiatServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function setUp(): void
    {
        self::assertSafeTestDatabase();

        parent::setUp();

        $this->loadMigrationsFrom(__DIR__.'/../../core/database/migrations');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }

    protected static function assertSafeTestDatabase(): void
    {
        if ((string) env('DB_CONNECTION', 'sqlite') === 'sqlite') {
            return;
        }

        $database = trim((string) env('DB_DATABASE', ''));

        if ($database === '' || ! str_ends_with($database, '_test') || str_starts_with($database, 'db_sigcm')) {
            throw new \RuntimeException(
                "La suite del paquete SIAT solo puede usar SQLite en memoria o una base propia terminada en [_test]; recibió [{$database}]."
            );
        }
    }

    protected function getPackageProviders($app): array
    {
        return [CobrosServiceProvider::class, SiatServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        $app['config']->set('app.locale', 'es');
        $app['config']->set('app.fallback_locale', 'es');
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        $app['config']->set('cobros.default', 'fake');
        $app['config']->set('cobros.tenant.column', 'site_id');
        $app['config']->set('cache.default', 'array');
    }
}
