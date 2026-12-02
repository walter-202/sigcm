<?php

namespace Tests\Feature;

use RuntimeException;
use Tests\TestCase;

class TestingDatabaseGuardTest extends TestCase
{
    public function test_phpunit_declara_una_base_de_pruebas_postgresql_explicita(): void
    {
        $phpunit = (string) file_get_contents(base_path('phpunit.xml'));

        $this->assertStringContainsString('<env name="DB_CONNECTION" value="pgsql"/>', $phpunit);
        $this->assertStringContainsString('<env name="DB_DATABASE" value="db_sigcm_test"/>', $phpunit);
        $this->assertStringContainsString('<env name="DB_URL" value=""/>', $phpunit);
        $this->assertStringNotContainsString('value=":memory:"', $phpunit);
    }

    public function test_las_conexiones_de_la_suite_apuntan_a_una_base_de_pruebas(): void
    {
        $this->assertSame('pgsql', config('database.default'));
        $this->assertTrue(TestCase::isTestingDatabase(config('database.connections.pgsql.database')));
        $this->assertTrue(TestCase::isTestingDatabase(config('database.connections.pgsql_asistente.database')));
    }

    public function test_un_nombre_de_base_sin_sufijo_test_no_se_considera_base_de_pruebas(): void
    {
        $this->assertFalse(TestCase::isTestingDatabase('db_sigcm'));
        $this->assertFalse(TestCase::isTestingDatabase('sigcm_produccion'));
        $this->assertFalse(TestCase::isTestingDatabase(':memory:'));
        $this->assertFalse(TestCase::isTestingDatabase(null));
    }

    public function test_la_salvaguarda_aborta_si_la_conexion_principal_apunta_a_la_base_real(): void
    {
        $original = config('database.connections.pgsql.database');

        config(['database.connections.pgsql.database' => 'db_sigcm']);

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('db_sigcm');

            TestCase::assertTestingDatabase();
        } finally {
            config(['database.connections.pgsql.database' => $original]);
        }
    }

    public function test_la_salvaguarda_aborta_si_la_conexion_del_asistente_apunta_a_la_base_real(): void
    {
        $original = config('database.connections.pgsql_asistente.database');

        config(['database.connections.pgsql_asistente.database' => 'db_sigcm']);

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('pgsql_asistente');

            TestCase::assertTestingDatabase();
        } finally {
            config(['database.connections.pgsql_asistente.database' => $original]);
        }
    }

    public function test_la_salvaguarda_aborta_si_db_url_apunta_a_la_base_real(): void
    {
        $original = config('database.connections.pgsql.url');

        config(['database.connections.pgsql.url' => 'pgsql://usuario:clave@127.0.0.1:5432/db_sigcm']);

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('db_sigcm');

            TestCase::assertTestingDatabase();
        } finally {
            config(['database.connections.pgsql.url' => $original]);
        }
    }
}
