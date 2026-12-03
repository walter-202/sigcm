<?php

declare(strict_types=1);

namespace Walter\Cobros\Baneco\Tests;

use Illuminate\Database\Eloquent\Factories\Factory;
use Orchestra\Testbench\TestCase as Orchestra;
use Walter\Cobros\Baneco\BanecoServiceProvider;
use Walter\Cobros\CobrosServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function setUp(): void
    {
        parent::setUp();

        Factory::guessFactoryNamesUsing(
            fn (string $modelName): string => 'Walter\\Cobros\\Database\\Factories\\'.class_basename($modelName).'Factory',
        );

        $this->loadMigrationsFrom(__DIR__.'/../../core/database/migrations');
    }

    protected function getPackageProviders($app): array
    {
        return [CobrosServiceProvider::class, BanecoServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        // Clave de aplicación efímera para la suite: nunca se versiona una
        // literal (GitGuardian la lee como credencial). El cifrado de la app
        // solo necesita 32 bytes y no se comparte entre corridas.
        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));

        $app['config']->set('database.default', 'pgsql');
        $app['config']->set('database.connections.pgsql', [
            'driver' => 'pgsql',
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'db_sigcm_test'),
            'username' => env('DB_USERNAME', 'postgres'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => 'utf8',
            'search_path' => 'public',
            'sslmode' => 'prefer',
            'timezone' => 'UTC',
        ]);

        $app['config']->set('cobros.default', 'fake');
        $app['config']->set('cobros.tenant.column', 'site_id');

        // La caché en memoria evita tocar Redis y hace deterministas los locks.
        $app['config']->set('cache.default', 'array');
    }
}
