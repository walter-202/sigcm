<?php

declare(strict_types=1);

namespace Walter\Waitlist\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use Walter\Waitlist\WaitlistServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function setUp(): void
    {
        self::assertSafeTestDatabase();

        parent::setUp();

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
                "La suite de waitlist solo puede usar SQLite en memoria o una base propia terminada en [_test]; recibió [{$database}]."
            );
        }
    }

    protected function getPackageProviders($app): array
    {
        return [WaitlistServiceProvider::class];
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
        $app['config']->set('waitlist.tenant.column', 'site_id');
    }
}
