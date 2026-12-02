<?php

declare(strict_types=1);

namespace Tests\Feature\Pulido;

use App\Models\Doctor;
use App\Models\User;
use Database\Seeders\DemoMedicoVinculadoSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * El seeder demo deja a la cuenta médico con perfil profesional para registrar
 * y firmar consultas propias; en producción el seeder no crea cuentas.
 */
class SeederDemoMedicoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
    }

    protected function tearDown(): void
    {
        $this->app->detectEnvironment(fn (): string => 'testing');
        DB::purge('pgsql');

        parent::tearDown();
    }

    public function test_la_cuenta_medico_demo_queda_vinculada_a_un_perfil_medico(): void
    {
        $this->inRollback(function (): void {
            User::query()->where('email', DemoMedicoVinculadoSeeder::DEMO_MEDICO_EMAIL)->update([
                'is_active' => true,
            ]);

            (new DemoMedicoVinculadoSeeder)->setContainer($this->app)->__invoke();

            $medico = User::query()->where('email', DemoMedicoVinculadoSeeder::DEMO_MEDICO_EMAIL)->firstOrFail();

            $this->assertNotNull($medico->doctor);
            $this->assertTrue($medico->doctor->is_active);
            $this->assertSame($medico->getKey(), $medico->doctor->user_id);
            $this->assertSame(
                $medico->getKey(),
                Doctor::query()->whereKey($medico->doctor->getKey())->value('user_id'),
            );
        });
    }

    public function test_el_seeder_demo_es_idempotente_y_no_duplica_perfiles(): void
    {
        $this->inRollback(function (): void {
            (new DemoMedicoVinculadoSeeder)->setContainer($this->app)->__invoke();
            $perfilesTrasPrimera = Doctor::query()->count();
            $vinculadoTrasPrimera = User::query()
                ->where('email', DemoMedicoVinculadoSeeder::DEMO_MEDICO_EMAIL)
                ->firstOrFail()
                ->doctor?->getKey();

            (new DemoMedicoVinculadoSeeder)->setContainer($this->app)->__invoke();

            $this->assertSame($perfilesTrasPrimera, Doctor::query()->count());
            $this->assertSame(
                $vinculadoTrasPrimera,
                User::query()
                    ->where('email', DemoMedicoVinculadoSeeder::DEMO_MEDICO_EMAIL)
                    ->firstOrFail()
                    ->doctor?->getKey(),
            );
        });
    }

    public function test_en_produccion_el_seeder_principal_solo_crea_roles(): void
    {
        $this->inRollback(function (): void {
            $usuariosAntes = User::query()->count();
            $perfilesAntes = Doctor::query()->count();

            $this->app->detectEnvironment(fn (): string => 'production');
            $this->assertTrue($this->app->isProduction());

            (new RolesAndPermissionsSeeder)->setContainer($this->app)->__invoke();

            $this->assertSame($usuariosAntes, User::query()->count());
            $this->assertSame($perfilesAntes, Doctor::query()->count());
        });
    }

    /**
     * @param  callable(): void  $callback
     */
    private function inRollback(callable $callback): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $callback();
        } finally {
            $connection->rollBack();
        }
    }
}
