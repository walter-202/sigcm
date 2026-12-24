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

        if (env('DB_CONNECTION') !== 'pgsql' || env('DB_DATABASE') !== 'cobros_siat_test') {
            throw new \RuntimeException('SIAT requiere SQLite en memoria o la base exclusiva cobros_siat_test en PostgreSQL.');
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
        if (env('DB_CONNECTION') === 'pgsql' && env('DB_DATABASE') === 'cobros_siat_test') {
            $app['config']->set('database.default', 'pgsql');
            $app['config']->set('database.connections.pgsql', [
                'driver' => 'pgsql',
                'host' => env('DB_HOST', '127.0.0.1'),
                'port' => env('DB_PORT', 5432),
                'database' => 'cobros_siat_test',
                'username' => env('DB_USERNAME', 'postgres'),
                'password' => env('DB_PASSWORD', ''),
                'timezone' => 'UTC',
            ]);
        }

        $app['config']->set('cobros.default', 'fake');
        $app['config']->set('cobros.tenant.column', 'site_id');
        $app['config']->set('cache.default', 'array');
    }
}
