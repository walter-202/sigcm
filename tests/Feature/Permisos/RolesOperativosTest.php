<?php

declare(strict_types=1);

namespace Tests\Feature\Permisos;

use App\Enums\RoleLabel;
use App\Filament\Resources\Roles\Pages\EditRole;
use App\Filament\Resources\Roles\RoleResource;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Models\Service;
use App\Models\ServicePrice;
use App\Models\Site;
use App\Models\User;
use App\Policies\ServicePricePolicy;
use App\Policies\UserPolicy;
use App\Support\Shield\RolePermissionTemplates;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * P1-N: roles operativos y Shield entendible.
 *
 * Se añade **solo** «Administrador de sede»: gestiona su sede y sus usuarios,
 * el catálogo de servicios y precios de su sede, la caja y la verificación de
 * transferencias de su sede. No se crea un rol de cajero.
 */
class RolesOperativosTest extends TestCase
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

    private function adminDeSede(Site $site, string $email = 'admin@sigcm.local'): User
    {
        /** @var User $user */
        $user = User::query()->where('email', $email)->firstOrFail();
        $user->syncRoles([RolesAndPermissionsSeeder::ADMIN_SEDE_ROLE]);
        $user->sites()->sync([$site->id]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user->refresh();
    }

    public function test_el_seeder_siembra_solo_el_rol_administrador_de_sede(): void
    {
        $this->enTransaccion(function (): void {
            $this->seed(RolesAndPermissionsSeeder::class);
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            $this->assertTrue(Role::query()->where('name', 'admin_sede')->exists());

            $role = Role::query()->where('name', 'admin_sede')->firstOrFail();
            $permissions = $role->permissions()->pluck('name')->all();

            // Verifica transferencias y administra su sede.
            $this->assertContains('Verify:Payment', $permissions);
            $this->assertContains('ViewAny:CobrosReport', $permissions);
            $this->assertContains('Update:Site', $permissions);
            $this->assertContains('Create:ServicePrice', $permissions);
            $this->assertContains('ViewAny:User', $permissions);
            // Verificar no se le regala a recepción.
            $recepcion = Role::query()->where('name', 'recepcion')->firstOrFail();
            $this->assertNotContains('Verify:Payment', $recepcion->permissions()->pluck('name')->all());
        });
    }

    public function test_no_se_crea_un_rol_de_cajero(): void
    {
        $this->enTransaccion(function (): void {
            $this->seed(RolesAndPermissionsSeeder::class);
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            $this->assertFalse(
                Role::query()->where('name', 'cajero')->exists(),
                'La decisión de producto es no crear un rol de cajero.',
            );
        });
    }

    public function test_las_etiquetas_de_rol_estan_en_espanol(): void
    {
        $this->assertSame('Recepción', RoleLabel::labelFor('recepcion'));
        $this->assertSame('Médico', RoleLabel::labelFor('medico'));
        $this->assertSame('Administrador de sede', RoleLabel::labelFor('admin_sede'));
        $this->assertSame('Superadministrador', RoleLabel::labelFor('super_admin'));
        $this->assertSame('Recepción', RoleResource::roleLabel('recepcion'));
    }

    public function test_shield_no_muestra_el_guard_ni_la_ruta_del_modelo(): void
    {
        $this->assertFalse(
            (bool) config('filament-shield.shield_resource.show_model_path'),
            'La ruta App\\Models\\X no debe aparecer en la pantalla de roles.',
        );

        // Las etiquetas de permisos están localizadas en español. El archivo de la
        // app (`lang/es/filament-shield.resource_permission_prefixes_labels.php`)
        // se publica como guía; las claves visibles vienen del paquete en `es`.
        $this->assertTrue(config('filament-shield.localization.enabled'));
        $this->assertSame('Crear', __('filament-shield::filament-shield.resource_permission_prefixes_labels.create'));
        $this->assertSame('Actualizar', __('filament-shield::filament-shield.resource_permission_prefixes_labels.update'));
        $this->assertSame('Reordenar', __('filament-shield::filament-shield.resource_permission_prefixes_labels.reorder'));

        // La tabla de roles ya no pinta la columna «Guard»: en SIGCM siempre es
        // `web` y no aporta nada a quien administra la clínica.
        $source = (string) file_get_contents(
            (new \ReflectionClass(RoleResource::class))->getFileName() ?: '',
        );

        $this->assertStringNotContainsString('guard_name', $source, 'El rol no debe mostrar el guard.');
        $this->assertStringContainsString("TextColumn::make('name')", $source);
    }

    public function test_el_administrador_de_sede_solo_administra_usuarios_de_su_sede(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $adminCentral = $this->adminDeSede($sedes['central']);

            /** @var User $deCentral */
            $deCentral = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $deCentral->sites()->sync([$sedes['central']->id]);

            /** @var User $deNorte */
            $deNorte = User::query()->where('email', 'recepcion.norte@sigcm.local')->firstOrFail();
            $deNorte->sites()->sync([$sedes['norte']->id]);

            $policy = new UserPolicy;

            $this->assertTrue($policy->viewAny($adminCentral));
            $this->assertTrue($policy->view($adminCentral, $deCentral));
            $this->assertFalse($policy->view($adminCentral, $deNorte), 'No debe ver usuarios de otra sede.');
            $this->assertFalse($policy->update($adminCentral, $deNorte));
            $this->assertTrue($policy->update($adminCentral, $deCentral));

            // Un administrador de sede no puede tocar una cuenta super_admin.
            /** @var User $superAdmin */
            $superAdmin = User::query()->where('email', 'medico@sigcm.local')->firstOrFail();
            $superAdmin->syncRoles(['super_admin']);
            $superAdmin->sites()->sync([$sedes['central']->id]);
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            $adminCentral->refresh();

            $this->assertTrue($policy->update($adminCentral, $superAdmin->refresh()) === false);
        });
    }

    public function test_el_administrador_de_sede_solo_cambia_precios_de_su_sede(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $adminCentral = $this->adminDeSede($sedes['central']);

            $service = Service::factory()->create();
            $precioCentral = ServicePrice::factory()->for($service)->price('100.00')->create(['site_id' => $sedes['central']->id]);
            $precioNorte = ServicePrice::factory()->for($service)->price('180.00')->create(['site_id' => $sedes['norte']->id]);

            $policy = new ServicePricePolicy;

            $this->assertTrue($policy->view($adminCentral, $precioCentral));
            $this->assertTrue($policy->update($adminCentral, $precioCentral));
            $this->assertFalse($policy->view($adminCentral, $precioNorte), 'No debe tocar precios de otra sede.');
            $this->assertFalse($policy->update($adminCentral, $precioNorte));
        });
    }

    public function test_el_administrador_de_sede_no_ve_credenciales_bancarias(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $adminCentral = $this->adminDeSede($sedes['central']);

            $this->assertFalse(
                $adminCentral->can('ViewAny:CobrosCredential'),
                'Las credenciales del banco siguen siendo solo de administración global.',
            );
        });
    }

    public function test_la_pantalla_de_roles_ofrece_plantillas_por_rol(): void
    {
        $this->enTransaccion(function (): void {
            $this->seed(RolesAndPermissionsSeeder::class);
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            /** @var User $admin */
            $admin = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();
            $admin->syncRoles(['super_admin']);
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            $role = Role::query()->where('name', 'admin_sede')->firstOrFail();

            $this->actingAs($admin);

            // La plantilla de administrador de sede marca verificar pagos en el
            // formulario, sin tener que buscar el permiso a mano.
            Livewire::test(EditRole::class, ['record' => $role->id])
                ->assertOk()
                ->callAction('aplicarPlantilla', data: ['template' => 'admin_sede'])
                ->assertHasNoActionErrors();

            $this->assertNotEmpty(RolePermissionTemplates::permissionsFor('admin_sede'));
            $this->assertContains('Verify:Payment', RolePermissionTemplates::permissionsFor('admin_sede'));
        });
    }

    public function test_al_crear_un_usuario_se_puede_asignar_la_sede(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            /** @var User $admin */
            $admin = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();
            $admin->syncRoles(['super_admin']);
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            $this->actingAs($admin);

            Livewire::test(CreateUser::class)
                ->fillForm([
                    'name' => 'Recepción Nueva Norte',
                    'email' => 'recepcion.nueva@example.test',
                    'roles' => [Role::query()->where('name', 'recepcion')->value('id')],
                    'site_ids' => [$sedes['norte']->id],
                    'is_active' => true,
                    'password' => 'PasswordSeguro2026!',
                    'password_confirmation' => 'PasswordSeguro2026!',
                ])
                ->call('create')
                ->assertHasNoFormErrors();

            /** @var User $newUser */
            $newUser = User::query()->where('email', 'recepcion.nueva@example.test')->firstOrFail();

            $this->assertTrue(
                $newUser->sites()->whereKey($sedes['norte']->id)->exists(),
                'El alta de usuario debe guardar la sede elegida.',
            );
        });
    }
}
