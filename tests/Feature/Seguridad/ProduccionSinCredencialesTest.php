<?php

declare(strict_types=1);

namespace Tests\Feature\Seguridad;

use App\Console\Commands\CreateAdminCommand;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ProduccionSinCredencialesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        // La caché en base de datos dentro de la transacción de la prueba provoca un rollback implícito al vaciarla.
        config(['cache.default' => 'array']);
        DB::purge('pgsql');
    }

    protected function tearDown(): void
    {
        $this->app->detectEnvironment(fn (): string => 'testing');
        DB::purge('pgsql');

        parent::tearDown();
    }

    public function test_entrypoint_de_produccion_no_ejecuta_seeders_con_credenciales_fijas(): void
    {
        $entrypoint = (string) file_get_contents(base_path('docker/entrypoint.sh'));

        preg_match_all('/artisan\s+db:seed\b[^\n]*/', $entrypoint, $seedCommands);

        $this->assertNotEmpty($seedCommands[0], 'El entrypoint debe sincronizar roles y permisos.');

        foreach ($seedCommands[0] as $seedCommand) {
            $this->assertStringContainsString('--class=RolesAndPermissionsSeeder', $seedCommand);
        }

        $this->assertStringNotContainsString('DatabaseSeeder', $entrypoint);
        $this->assertStringContainsString('sigcm:create-admin --no-interaction', $entrypoint);
    }

    public function test_no_hay_contrasenas_de_bd_versionadas_en_el_repo(): void
    {
        $previousFixedPassword = implode('', ['Clinica', 'Secure', '20', '26', '!']);

        $files = array_merge(
            [base_path('render.yaml'), base_path('config/database.php'), base_path('.env.example')],
            glob(base_path('sql/02_*.sql')) ?: [],
        );

        $this->assertCount(4, $files);

        foreach ($files as $file) {
            $this->assertStringNotContainsString($previousFixedPassword, (string) file_get_contents($file), basename($file));
        }

        $dclScript = (string) file_get_contents(glob(base_path('sql/02_*.sql'))[0]);
        $this->assertDoesNotMatchRegularExpression('/PASSWORD\s+\'/i', $dclScript);
        $this->assertDoesNotMatchRegularExpression('/ALTER\s+(USER|ROLE)\s+asistente_clinica_web/i', $dclScript);

        $renderBlueprint = (string) file_get_contents(base_path('render.yaml'));
        foreach (['DB_ASISTENTE_PASSWORD', 'ADMIN_EMAIL', 'ADMIN_PASSWORD'] as $secretKey) {
            $this->assertMatchesRegularExpression("/- key: {$secretKey}\\n\\s+sync: false/", $renderBlueprint);
        }

        $this->assertMatchesRegularExpression('/^DB_ASISTENTE_PASSWORD=$/m', (string) file_get_contents(base_path('.env.example')));
        $this->assertMatchesRegularExpression(
            "/'password' => env\\('DB_ASISTENTE_PASSWORD'\\),/",
            (string) file_get_contents(base_path('config/database.php')),
        );
    }

    public function test_seeder_demo_no_corre_en_produccion(): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $demoAdmin = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();
            $lockedPassword = $this->contrasenaAleatoria();
            $demoAdmin->forceFill(['is_active' => false, 'password' => $lockedPassword])->save();

            $lockedHash = (string) DB::table('users')->where('email', 'admin@sigcm.local')->value('password');

            $usersBefore = User::query()->count();
            $appointmentsBefore = DB::table('appointments')->count();

            $this->app->detectEnvironment(fn (): string => 'production');
            $this->assertTrue($this->app->isProduction());

            (new DatabaseSeeder)->setContainer($this->app)->__invoke();

            $this->assertSame($usersBefore, User::query()->count());
            $this->assertSame($appointmentsBefore, DB::table('appointments')->count());
            $this->assertSame($lockedHash, (string) DB::table('users')->where('email', 'admin@sigcm.local')->value('password'));
            $this->assertFalse(
                (bool) DB::table('users')->where('email', 'admin@sigcm.local')->value('is_active'),
                'El seeder no debe reactivar ni reescribir cuentas existentes en producción.',
            );

            foreach ([RolesAndPermissionsSeeder::SUPER_ADMIN_ROLE, RolesAndPermissionsSeeder::MEDICO_ROLE, RolesAndPermissionsSeeder::RECEPCION_ROLE] as $roleName) {
                $this->assertTrue(Role::query()->where('name', $roleName)->exists());
            }
        } finally {
            $connection->rollBack();
        }
    }

    public function test_seeder_demo_sigue_corriendo_en_testing(): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            User::query()->where('email', 'medico@sigcm.local')->update(['is_active' => false]);

            (new DatabaseSeeder)->setContainer($this->app)->__invoke();

            $medico = User::query()->where('email', 'medico@sigcm.local')->firstOrFail();
            $this->assertTrue((bool) $medico->is_active);
            $this->assertTrue($medico->hasRole(RolesAndPermissionsSeeder::MEDICO_ROLE));
        } finally {
            $connection->rollBack();
        }
    }

    public function test_create_admin_crea_super_admin_si_no_existe(): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $plainPassword = $this->contrasenaAleatoria();

            $this->artisan('sigcm:create-admin', ['--email' => 'prueba@example.test', '--password' => $plainPassword])
                ->doesntExpectOutputToContain($plainPassword)
                ->assertSuccessful();

            $admin = User::query()->where('email', 'prueba@example.test')->firstOrFail();
            $this->assertTrue(Hash::check($plainPassword, (string) DB::table('users')->where('email', 'prueba@example.test')->value('password')));
            $this->assertTrue((bool) $admin->is_active);
            $this->assertTrue($admin->hasRole(RolesAndPermissionsSeeder::SUPER_ADMIN_ROLE));
        } finally {
            $connection->rollBack();
        }
    }

    public function test_create_admin_no_resetea_contrasena_existente(): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $originalPassword = $this->contrasenaAleatoria();
            $existing = User::factory()->create([
                'email' => 'existente@example.test',
                'password' => Hash::make($originalPassword),
                'is_active' => false,
            ]);
            $originalHash = (string) DB::table('users')->where('email', 'existente@example.test')->value('password');

            $this->artisan('sigcm:create-admin', [
                '--email' => 'existente@example.test',
                '--password' => $this->contrasenaAleatoria(),
            ])->assertSuccessful();

            $existing->refresh();
            $this->assertSame($originalHash, (string) DB::table('users')->where('email', 'existente@example.test')->value('password'));
            $this->assertTrue(Hash::check($originalPassword, (string) DB::table('users')->where('email', 'existente@example.test')->value('password')));
            $this->assertFalse((bool) DB::table('users')->where('email', 'existente@example.test')->value('is_active'));
            $this->assertFalse($existing->hasRole(RolesAndPermissionsSeeder::SUPER_ADMIN_ROLE));
            $this->assertSame(1, User::query()->where('email', 'existente@example.test')->count());
        } finally {
            $connection->rollBack();
        }
    }

    /**
     * Valores efímeros de prueba: no son credenciales reales ni deben quedar como literales en el archivo.
     */
    private function contrasenaAleatoria(): string
    {
        return bin2hex(random_bytes(16));
    }

    public function test_create_admin_rechaza_contrasena_corta_o_correo_invalido(): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $this->artisan('sigcm:create-admin', [
                '--email' => 'corta@example.test',
                '--password' => str_repeat('x', CreateAdminCommand::MIN_PASSWORD_LENGTH - 1),
            ])->assertFailed();
            $this->artisan('sigcm:create-admin', [
                '--email' => 'no-es-correo',
                '--password' => $this->contrasenaAleatoria(),
            ])->assertFailed();
            $this->artisan('sigcm:create-admin', ['--email' => 'sin-clave@example.test', '--no-interaction' => true])
                ->assertFailed();

            $this->assertFalse(User::query()->whereIn('email', ['corta@example.test', 'no-es-correo', 'sin-clave@example.test'])->exists());
        } finally {
            $connection->rollBack();
        }
    }
}
