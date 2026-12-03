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
        // Antes de `parent::setUp()`: ahí corre `RefreshDatabase`, que migra y
        // vacía la base. Nunca debe alcanzar una base de la aplicación.
        self::assertSafeTestDatabase();

        parent::setUp();

        Factory::guessFactoryNamesUsing(
            fn (string $modelName): string => 'Walter\\Cobros\\Database\\Factories\\'.class_basename($modelName).'Factory',
        );

        $this->loadMigrationsFrom(__DIR__.'/../../core/database/migrations');
    }

    /**
     * Nombre de base resuelto para PostgreSQL.
     *
     * `:memory:` (el valor de SQLite en `phpunit.xml`) no es una base de
     * PostgreSQL: cuando se elige pgsql sin `DB_DATABASE`, se usa la base propia
     * del paquete. Nunca se cae a las bases de la aplicación.
     */
    protected static function postgresDatabase(): string
    {
        $database = trim((string) env('DB_DATABASE', ''));

        if ($database === '' || $database === ':memory:') {
            return 'db_cobros_baneco_test';
        }

        return $database;
    }

    /**
     * La suite del paquete nunca debe tocar las bases de la aplicación
     * (`db_sigcm`, `db_sigcm_test`) ni una base ajena: solo SQLite en memoria o
     * una base propia terminada en `_test` (por defecto `db_cobros_baneco_test`).
     */
    protected static function assertSafeTestDatabase(): void
    {
        if ((string) env('DB_CONNECTION', 'sqlite') === 'sqlite') {
            return;
        }

        $database = self::postgresDatabase();

        if (! str_ends_with($database, '_test')) {
            throw new \RuntimeException(
                "La suite del paquete solo puede usar una base terminada en [_test]; recibió [{$database}]. "
                .'Exporta DB_DATABASE con una base propia (por ejemplo db_cobros_baneco_test) o deja SQLite en memoria.'
            );
        }

        if (str_starts_with($database, 'db_sigcm')) {
            throw new \RuntimeException(
                "La suite del paquete no debe usar la base de la aplicación [{$database}]: usa una base propia "
                .'(por ejemplo db_cobros_baneco_test) o deja SQLite en memoria.'
            );
        }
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

        // Por defecto SQLite en memoria: la suite del paquete nunca toca una
        // base compartida (antes apuntaba a `db_sigcm_test` en el puerto 5432,
        // que en la máquina de QA es otra base). Para PostgreSQL se pasan las
        // variables por entorno; la base debe ser propia y terminar en `_test`.
        $default = (string) env('DB_CONNECTION', 'sqlite');

        $app['config']->set('database.default', $default);

        if ($default === 'sqlite') {
            $app['config']->set('database.connections.sqlite', [
                'driver' => 'sqlite',
                'database' => env('DB_DATABASE', ':memory:'),
                'prefix' => '',
                'foreign_key_constraints' => true,
            ]);

            return;
        }

        $app['config']->set('database.connections.pgsql', [
            'driver' => 'pgsql',
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => self::postgresDatabase(),
            'username' => env('DB_USERNAME', 'postgres'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => 'utf8',
            'search_path' => 'public',
            'sslmode' => 'prefer',
            // La sesión de PostgreSQL siempre en UTC: aunque el servidor corra
            // en America/La_Paz, los `timestamptz` se leen como instantes.
            'timezone' => 'UTC',
        ]);

        $app['config']->set('cobros.default', 'fake');
        $app['config']->set('cobros.tenant.column', 'site_id');

        // La caché en memoria evita tocar Redis y hace deterministas los locks.
        $app['config']->set('cache.default', 'array');
    }
}
