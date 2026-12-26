<?php

declare(strict_types=1);

namespace Tests\Feature\Permisos;

use App\Filament\Resources\Sites\Pages\ListSites;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\UserResource;
use App\Models\Site;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * R1 · Escalada de privilegios desde la administración de una sede.
 *
 * QA la reprodujo en el navegador como `admin_sede` de Sede Norte: se puso
 * `super_admin`, se agregó Central, cambió su propio rol, dio `super_admin` a
 * recepción, movió a recepción a Central, creó un usuario `super_admin` en
 * Central y desactivó su cuenta. El formulario solo mostraba las opciones: el
 * servidor aceptaba cualquier payload. Aquí se prueba con `set()` de valores
 * prohibidos, que es la vía real de un cliente manipulado.
 */
class EscaladaAdminSedeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        DB::purge('pgsql_asistente');
        Filament::setCurrentPanel('admin');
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
     * @return array{central: Site, norte: Site}
     */
    private function sedes(): array
    {
        $central = Site::query()->orderBy('id')->firstOrFail();
        $norte = Site::query()->whereKeyNot($central->id)->firstOrFail();

        return ['central' => $central, 'norte' => $norte];
    }

    private function adminDeNorte(): User
    {
        $sedes = $this->sedes();

        /** @var User $user */
        $user = User::query()->where('email', 'admin.norte.qa@sigcm.local')->first()
            ?? User::query()->where('email', 'admin@sigcm.local')->firstOrFail();

        $user->forceFill(['name' => 'Administrador Sede Norte', 'is_active' => true])->save();
        $user->syncRoles([RolesAndPermissionsSeeder::ADMIN_SEDE_ROLE]);
        $user->sites()->sync([$sedes['norte']->id]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user->refresh();
    }

    private function recepcionDeNorte(): User
    {
        $sedes = $this->sedes();

        /** @var User $user */
        $user = User::query()->where('email', 'recepcion.norte@sigcm.local')->firstOrFail();
        $user->syncRoles([RolesAndPermissionsSeeder::RECEPCION_ROLE]);
        $user->sites()->sync([$sedes['norte']->id]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user->refresh();
    }

    private function roleId(string $name): int
    {
        return (int) Role::query()->where('name', $name)->value('id');
    }

    public function test_el_catalogo_solo_muestra_las_sedes_asignadas_al_administrador_local(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $this->actingAs($this->adminDeNorte());

            Livewire::test(ListSites::class)
                ->assertCanSeeTableRecords([$sedes['norte']])
                ->assertCanNotSeeTableRecords([$sedes['central']])
                ->searchTable($sedes['central']->name)
                ->assertCountTableRecords(0);
        });
    }

    public function test_el_catalogo_del_superadministrador_incluye_todas_las_sedes(): void
    {
        $this->enTransaccion(function (): void {
            $this->actingAs(User::whereEmail('admin@sigcm.local')->firstOrFail());
            Livewire::test(ListSites::class)->assertCanSeeTableRecords(array_values($this->sedes()));
        });
    }

    public function test_el_administrador_de_sede_no_puede_darse_super_admin(): void
    {
        $this->enTransaccion(function (): void {
            $admin = $this->adminDeNorte();
            $sedes = $this->sedes();

            $this->actingAs($admin);

            Livewire::test(EditUser::class, ['record' => $admin->getKey()])
                ->assertOk()
                ->set('data.roles', [$this->roleId('super_admin')])
                ->set('data.site_ids', [$sedes['norte']->id])
                ->call('save');

            $admin->refresh();

            $this->assertFalse($admin->hasRole('super_admin'), 'No debe poder ascenderse a super_admin.');
            $this->assertTrue($admin->hasRole('admin_sede'));
        });
    }

    public function test_el_administrador_de_sede_no_puede_agregarse_otra_sede(): void
    {
        $this->enTransaccion(function (): void {
            $admin = $this->adminDeNorte();
            $sedes = $this->sedes();

            $this->actingAs($admin);

            Livewire::test(EditUser::class, ['record' => $admin->getKey()])
                ->assertOk()
                ->set('data.roles', [$this->roleId('admin_sede')])
                ->set('data.site_ids', [$sedes['norte']->id, $sedes['central']->id])
                ->call('save');

            $admin->refresh();

            $this->assertFalse(
                $admin->sites()->whereKey($sedes['central']->id)->exists(),
                'No debe poder darse acceso a otra sede.',
            );
        });
    }

    public function test_el_administrador_de_sede_no_puede_quitarse_su_rol(): void
    {
        $this->enTransaccion(function (): void {
            $admin = $this->adminDeNorte();
            $sedes = $this->sedes();

            $this->actingAs($admin);

            Livewire::test(EditUser::class, ['record' => $admin->getKey()])
                ->assertOk()
                ->set('data.roles', [$this->roleId('recepcion')])
                ->set('data.site_ids', [$sedes['norte']->id])
                ->call('save');

            $this->assertTrue($admin->refresh()->hasRole('admin_sede'), 'No debe poder degradarse.');
        });
    }

    public function test_el_administrador_de_sede_no_da_super_admin_a_recepcion(): void
    {
        $this->enTransaccion(function (): void {
            $admin = $this->adminDeNorte();
            $recepcion = $this->recepcionDeNorte();
            $sedes = $this->sedes();

            $this->actingAs($admin);

            Livewire::test(EditUser::class, ['record' => $recepcion->getKey()])
                ->assertOk()
                ->set('data.roles', [$this->roleId('super_admin')])
                ->set('data.site_ids', [$sedes['norte']->id])
                ->call('save');

            $this->assertFalse($recepcion->refresh()->hasRole('super_admin'));
            $this->assertTrue($recepcion->hasRole('recepcion'));
        });
    }

    public function test_el_administrador_de_sede_no_mueve_a_recepcion_a_otra_sede(): void
    {
        $this->enTransaccion(function (): void {
            $admin = $this->adminDeNorte();
            $recepcion = $this->recepcionDeNorte();
            $sedes = $this->sedes();

            $this->actingAs($admin);

            Livewire::test(EditUser::class, ['record' => $recepcion->getKey()])
                ->assertOk()
                ->set('data.roles', [$this->roleId('recepcion')])
                ->set('data.site_ids', [$sedes['central']->id])
                ->call('save')
                ->assertHasErrors();

            $recepcion->refresh();

            $this->assertTrue($recepcion->sites()->whereKey($sedes['norte']->id)->exists());
            $this->assertFalse($recepcion->sites()->whereKey($sedes['central']->id)->exists());
        });
    }

    public function test_el_administrador_de_sede_no_crea_un_super_admin_en_otra_sede(): void
    {
        $this->enTransaccion(function (): void {
            $admin = $this->adminDeNorte();
            $sedes = $this->sedes();

            $this->actingAs($admin);

            Livewire::test(CreateUser::class)
                ->fillForm([
                    'name' => 'Intruso Global',
                    'email' => 'intruso@example.test',
                    'roles' => [$this->roleId('super_admin')],
                    'site_ids' => [$sedes['central']->id],
                    'is_active' => true,
                    'password' => 'PasswordSeguro2026!',
                    'password_confirmation' => 'PasswordSeguro2026!',
                ])
                ->call('create')
                ->assertHasErrors();

            $this->assertFalse(
                User::query()->where('email', 'intruso@example.test')->exists(),
                'No debe crearse la cuenta con un rol y una sede ajenos.',
            );
        });
    }

    public function test_el_administrador_de_sede_no_desactiva_su_cuenta(): void
    {
        $this->enTransaccion(function (): void {
            $admin = $this->adminDeNorte();
            $sedes = $this->sedes();

            $this->actingAs($admin);

            Livewire::test(EditUser::class, ['record' => $admin->getKey()])
                ->assertOk()
                ->set('data.roles', [$this->roleId('admin_sede')])
                ->set('data.site_ids', [$sedes['norte']->id])
                ->set('data.is_active', false)
                ->call('save');

            $this->assertTrue((bool) $admin->refresh()->getAttribute('is_active'), 'No debe desactivarse.');
        });
    }

    public function test_el_administrador_de_sede_crea_un_usuario_normal_en_su_sede(): void
    {
        $this->enTransaccion(function (): void {
            $admin = $this->adminDeNorte();
            $sedes = $this->sedes();

            $this->actingAs($admin);

            Livewire::test(CreateUser::class)
                ->fillForm([
                    'name' => 'Recepción Nueva Norte',
                    'email' => 'recepcion.nueva.norte@example.test',
                    'roles' => [$this->roleId('recepcion')],
                    'site_ids' => [$sedes['norte']->id],
                    'is_active' => true,
                    'password' => 'PasswordSeguro2026!',
                    'password_confirmation' => 'PasswordSeguro2026!',
                ])
                ->call('create')
                ->assertHasNoFormErrors();

            /** @var User $nuevo */
            $nuevo = User::query()->where('email', 'recepcion.nueva.norte@example.test')->firstOrFail();

            $this->assertTrue($nuevo->hasRole('recepcion'));
            $this->assertTrue($nuevo->sites()->whereKey($sedes['norte']->id)->exists());
        });
    }

    public function test_el_administrador_de_sede_no_crea_un_usuario_sin_sede(): void
    {
        $this->enTransaccion(function (): void {
            $admin = $this->adminDeNorte();

            $this->actingAs($admin);

            // La cuenta sin sede no puede operar: se rechaza en servidor aunque
            // el formulario se envíe sin el campo.
            Livewire::test(CreateUser::class)
                ->fillForm([
                    'name' => 'Sin Sede',
                    'email' => 'sin.sede@example.test',
                    'roles' => [$this->roleId('recepcion')],
                    'site_ids' => [],
                    'is_active' => true,
                    'password' => 'PasswordSeguro2026!',
                    'password_confirmation' => 'PasswordSeguro2026!',
                ])
                ->call('create')
                ->assertHasErrors();

            $this->assertFalse(User::query()->where('email', 'sin.sede@example.test')->exists());
        });
    }

    public function test_el_administrador_de_sede_no_ve_cuentas_de_otra_sede_en_el_listado(): void
    {
        $this->enTransaccion(function (): void {
            $admin = $this->adminDeNorte();
            $sedes = $this->sedes();

            /** @var User $recepcionCentral */
            $recepcionCentral = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $recepcionCentral->sites()->sync([$sedes['central']->id]);

            /** @var User $recepcionNorte */
            $recepcionNorte = User::query()->where('email', 'recepcion.norte@sigcm.local')->firstOrFail();
            $recepcionNorte->sites()->sync([$sedes['norte']->id]);

            $this->actingAs($admin);

            Livewire::test(ListUsers::class)
                ->assertOk()
                ->assertCanSeeTableRecords([$recepcionNorte])
                ->assertCanNotSeeTableRecords([$recepcionCentral]);

            // Y la consulta del recurso tampoco las trae.
            $this->assertFalse(
                UserResource::getEloquentQuery()->whereKey($recepcionCentral->id)->exists(),
                'El listado no debe exponer cuentas de otras sedes.',
            );
        });
    }

    public function test_el_administrador_de_sede_no_abre_la_ficha_de_otra_sede(): void
    {
        $this->enTransaccion(function (): void {
            $admin = $this->adminDeNorte();
            $sedes = $this->sedes();

            /** @var User $recepcionCentral */
            $recepcionCentral = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $recepcionCentral->sites()->sync([$sedes['central']->id]);
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            $this->actingAs($admin);

            // La consulta está acotada: la cuenta ajena ni siquiera se resuelve.
            $this->assertFalse(
                UserResource::getEloquentQuery()->whereKey($recepcionCentral->id)->exists(),
            );

            Livewire::test(EditUser::class, ['record' => $recepcionCentral->getKey()])
                ->assertNotFound();
        });
    }
}
