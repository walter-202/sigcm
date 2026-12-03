<?php

declare(strict_types=1);

namespace Tests\Feature\Cobros;

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Matriz de permisos de cobros (#37–#40).
 *
 * Corre el seeder completo, que es la única fuente de verdad en producción: si
 * los permisos no están ahí, un despliegue los borra.
 */
class PermisosCobrosTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
    }

    /**
     * @param  callable(): void  $test
     */
    private function enTransaccion(callable $test): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $test();
        } finally {
            $connection->rollBack();
        }
    }

    /**
     * @return list<string>
     */
    private function permissionsOf(string $roleName): array
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $role = Role::query()->where('name', $roleName)->where('guard_name', 'web')->firstOrFail();

        return $role->permissions()->pluck('name')->sort()->values()->all();
    }

    public function test_el_seeder_deja_la_matriz_de_cobros_completa(): void
    {
        $this->enTransaccion(function (): void {
            $this->seed(RolesAndPermissionsSeeder::class);

            $superAdmin = $this->permissionsOf('super_admin');
            $recepcion = $this->permissionsOf('recepcion');
            $medico = $this->permissionsOf('medico');

            // Administración: todo.
            foreach ([
                'ViewAny:Charge', 'View:Charge', 'Create:Charge', 'Update:Charge',
                'ViewAny:Payment', 'View:Payment', 'Create:Payment', 'Update:Payment', 'Verify:Payment',
                'ViewAny:CashSession', 'View:CashSession', 'Create:CashSession', 'Update:CashSession',
                'ViewAny:CobrosReport',
                'ViewAny:Service', 'View:Service', 'Create:Service', 'Update:Service', 'Delete:Service',
                'ViewAny:ServicePrice', 'View:ServicePrice', 'Create:ServicePrice', 'Update:ServicePrice',
            ] as $permission) {
                $this->assertContains($permission, $superAdmin, "super_admin debe tener {$permission}.");
            }

            // Recepción: registra pagos y abre/cierra caja, pero NO verifica.
            foreach ([
                'ViewAny:Charge', 'View:Charge', 'Create:Charge',
                'ViewAny:Payment', 'View:Payment', 'Create:Payment',
                'ViewAny:CashSession', 'View:CashSession', 'Create:CashSession', 'Update:CashSession',
                'ViewAny:Service', 'View:Service',
            ] as $permission) {
                $this->assertContains($permission, $recepcion, "recepción debe tener {$permission}.");
            }

            $this->assertNotContains('Verify:Payment', $recepcion, 'Recepción no debe verificar pagos.');
            $this->assertNotContains('ViewAny:CobrosReport', $recepcion);

            // Médico: solo lectura de catálogo y cobros.
            foreach (['ViewAny:Charge', 'View:Charge', 'ViewAny:Payment', 'View:Payment', 'ViewAny:Service', 'View:Service'] as $permission) {
                $this->assertContains($permission, $medico, "el médico debe tener {$permission}.");
            }

            foreach (['Create:Payment', 'Verify:Payment', 'Create:CashSession', 'Create:Service'] as $permission) {
                $this->assertNotContains($permission, $medico, "el médico no debe tener {$permission}.");
            }
        });
    }

    public function test_correr_el_seeder_no_quita_los_permisos_de_cobros(): void
    {
        $this->enTransaccion(function (): void {
            $this->seed(RolesAndPermissionsSeeder::class);

            $before = $this->permissionsOf('recepcion');

            $this->seed(RolesAndPermissionsSeeder::class);

            $this->assertSame($before, $this->permissionsOf('recepcion'));
        });
    }

    public function test_las_politicas_responden_por_permiso(): void
    {
        $this->enTransaccion(function (): void {
            $this->seed(RolesAndPermissionsSeeder::class);
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            $admin = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();
            $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $medico = User::query()->where('email', 'medico@sigcm.local')->firstOrFail();

            $admin->syncRoles(['super_admin']);
            $recepcion->syncRoles(['recepcion']);
            $medico->syncRoles(['medico']);

            app(PermissionRegistrar::class)->forgetCachedPermissions();

            $this->assertTrue($admin->can('ViewAny:CobrosReport'));
            $this->assertTrue($recepcion->can('Create:Payment'));
            $this->assertFalse($recepcion->can('Verify:Payment'));
            $this->assertTrue($medico->can('View:Charge'));
            $this->assertFalse($medico->can('Create:Payment'));
        });
    }
}
