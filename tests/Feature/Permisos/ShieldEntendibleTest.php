<?php

declare(strict_types=1);

namespace Tests\Feature\Permisos;

use App\Enums\NavigationGroup;
use App\Filament\Resources\Roles\Pages\EditRole;
use App\Filament\Resources\Roles\Pages\ViewRole;
use App\Filament\Resources\Roles\RoleResource;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * R5 · Shield entendible: sin guard, sin rutas de modelo y con etiquetas.
 *
 * QA encontró en la edición de rol el campo «Guard» (`web`), el detalle con
 * rutas `App\Filament\...` bajo cada bloque y el título con el nombre técnico
 * (`Editar admin_sede`). Además, el menú lateral mostraba la clave cruda
 * `sigcm.nav.security_admin` porque faltaba la traducción.
 */
class ShieldEntendibleTest extends TestCase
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

    private function admin(): User
    {
        /** @var User $user */
        $user = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();
        $user->syncRoles(['super_admin']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user->refresh();
    }

    public function test_la_edicion_de_rol_no_muestra_el_guard_ni_la_ruta_del_modelo(): void
    {
        $this->enTransaccion(function (): void {
            $this->seed(RolesAndPermissionsSeeder::class);
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            $role = Role::query()->where('name', 'admin_sede')->firstOrFail();

            $this->actingAs($this->admin());

            $component = Livewire::test(EditRole::class, ['record' => $role->id])->assertOk();

            $guardFields = collect(
                $component->instance()->getSchema('form')->getFlatComponents(withHidden: true),
            )->filter(
                fn (mixed $c): bool => method_exists($c, 'getName') && $c->getName() === 'guard_name',
            );

            $this->assertCount(0, $guardFields, 'El formulario no debe declarar el campo Guard.');

            // Las rutas de modelo que Shield pinta bajo cada entidad son visible
            // text: se comprueba sobre el HTML sin claves de componente.
            // Se quitan atributos (ids y claves de componente) y se mira el
            // texto visible: Shield pinta la ruta como descripción de sección.
            $html = preg_replace('/\s(wire:[a-z-]+|id)="[^"]*"/', '', $component->html()) ?? '';

            $text = $this->visibleText($html);

            $this->assertStringNotContainsString('App'.'\\Models\\', $text);
            $this->assertStringNotContainsString('App'.'\\Filament\\Resources\\Appointments', $text);
        });
    }

    public function test_el_titulo_del_rol_usa_la_etiqueta_en_espanol(): void
    {
        $this->enTransaccion(function (): void {
            $this->seed(RolesAndPermissionsSeeder::class);
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            $role = Role::query()->where('name', 'admin_sede')->firstOrFail();

            $this->actingAs($this->admin());

            $page = Livewire::test(EditRole::class, ['record' => $role->id]);

            $this->assertSame(
                __('roles.edit_title', ['label' => 'Administrador de sede']),
                $page->instance()->getTitle(),
            );
            $this->assertSame('Administrador de sede', $page->instance()->getBreadcrumb());
            $this->assertStringNotContainsString('admin_sede', $page->instance()->getTitle());

            $view = Livewire::test(ViewRole::class, ['record' => $role->id]);

            $this->assertSame('Rol Administrador de sede', $view->instance()->getTitle());
            $this->assertStringNotContainsString('admin_sede', $view->instance()->getTitle());
        });
    }

    public function test_el_detalle_del_rol_no_muestra_rutas_de_modelo(): void
    {
        $this->enTransaccion(function (): void {
            $this->seed(RolesAndPermissionsSeeder::class);
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            $role = Role::query()->where('name', 'recepcion')->firstOrFail();

            $this->actingAs($this->admin());

            $html = preg_replace(
                '/\s(wire:[a-z-]+|id)="[^"]*"/',
                '',
                Livewire::test(ViewRole::class, ['record' => $role->id])->assertOk()->html(),
            ) ?? '';

            $text = $this->visibleText($html);

            $this->assertStringNotContainsString('App'.'\\Models\\', $text);
            $this->assertStringNotContainsString('App'.'\\Filament\\Resources\\Appointments', $text);
        });
    }

    public function test_ninguna_etiqueta_de_navegacion_es_una_clave_de_traduccion(): void
    {
        // Recorre las etiquetas de navegación conocidas del panel: ninguna debe
        // quedar sin traducir (el menú mostraba `sigcm.nav.security_admin`).
        $keys = [
            'sigcm.nav.security_admin',
            'sigcm.nav.users',
            'sigcm.nav.patients',
            'sigcm.nav.appointments',
            'sigcm.nav.consultations',
            'sigcm.nav.doctors',
            'sigcm.nav.clinical_records',
            'sigcm.nav.medical_schedule',
            'sigcm.nav.audit_events',
        ];

        foreach ($keys as $key) {
            $this->assertTrue(
                Lang::has($key),
                "Falta la traducción de [{$key}].",
            );

            $this->assertNotSame(
                $key,
                __($key),
                "La etiqueta de [{$key}] se muestra como clave cruda.",
            );
        }

        $this->assertSame('Sedes y seguridad', __('sigcm.nav.security_admin'));
    }

    public function test_los_grupos_de_navegacion_estan_en_espanol(): void
    {
        foreach (NavigationGroup::cases() as $group) {
            $label = $group->getLabel();

            $this->assertStringNotContainsString('panel.clusters', $label);
            $this->assertNotSame('', trim($label));
        }
    }

    public function test_la_tabla_de_roles_muestra_la_etiqueta_no_el_nombre_tecnico(): void
    {
        $this->assertSame('Administrador de sede', RoleResource::roleLabel('admin_sede'));
        $this->assertSame('Recepción', RoleResource::roleLabel('recepcion'));
        $this->assertSame('Médico', RoleResource::roleLabel('medico'));
    }

    /**
     * Texto visible de la página: se quitan etiquetas y atributos, así el
     * `id`/`aria-labelledby` de los componentes con el FQCN no cuentan como
     * contenido.
     */
    private function visibleText(string $html): string
    {
        $withoutTags = preg_replace('/<[^>]*>/', ' ', $html) ?? '';

        return (string) preg_replace('/\s+/', ' ', $withoutTags);
    }
}
