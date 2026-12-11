<?php

namespace Tests;

use App\Http\Middleware\EnsureRoleMultiFactorAuthenticationIsEnabled;
use Illuminate\Database\ConfigurationUrlParser;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Las pruebas funcionales de otros módulos autentican cuentas semilla sin MFA;
        // la suite de seguridad reactiva este middleware explícitamente con withMiddleware().
        $this->withoutMiddleware(EnsureRoleMultiFactorAuthenticationIsEnabled::class);
    }

    /**
     * Conexiones PostgreSQL que usa la suite (rol principal y rol asistente DCL).
     *
     * @var list<string>
     */
    private const DATABASE_CONNECTIONS = ['pgsql', 'pgsql_asistente'];

    /**
     * Valida la base antes de que cualquier trait (RefreshDatabase, migraciones)
     * pueda tocar el motor.
     *
     * @return Application
     */
    public function createApplication()
    {
        $app = parent::createApplication();

        self::assertTestingDatabase();

        return $app;
    }

    /**
     * Aborta si la configuración resuelta apunta a una base que no es de pruebas.
     *
     * Sin esta salvaguarda, un .env heredado de producción, un DB_URL o un
     * phpunit.xml mal configurado harían que las pruebas leyeran y escribieran en
     * la base real (db_sigcm) en lugar de una base desechable.
     *
     * @throws RuntimeException
     */
    public static function assertTestingDatabase(): void
    {
        $default = config('database.default');

        $connections = array_values(array_unique(array_filter([
            is_string($default) ? $default : null,
            ...self::DATABASE_CONNECTIONS,
        ])));

        foreach ($connections as $connection) {
            $database = self::resolvedDatabaseName($connection);

            if (self::isTestingDatabase($database)) {
                continue;
            }

            throw new RuntimeException(sprintf(
                'La conexión [%s] apunta a la base [%s]. Las pruebas solo pueden usar una base terminada en [_test] (por ejemplo db_sigcm_test); revisa phpunit.xml, DB_URL y tu .env.',
                $connection,
                is_string($database) ? $database : get_debug_type($database),
            ));
        }
    }

    /**
     * Nombre de la base tal como lo resuelve Laravel, aplicando DB_URL si existe.
     */
    private static function resolvedDatabaseName(string $connection): mixed
    {
        return (new ConfigurationUrlParser)
            ->parseConfiguration(config("database.connections.{$connection}", []))['database'] ?? null;
    }

    /**
     * Determina si el nombre de la base de datos corresponde a una base de pruebas.
     */
    public static function isTestingDatabase(mixed $database): bool
    {
        return is_string($database) && str_ends_with($database, '_test');
    }
}
