<?php

declare(strict_types=1);

namespace Tests\Feature\Auditoria;

use App\Models\AuditEvent;
use App\Models\User;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\CreateRole;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\EditRole;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AuditoriaRolesShieldUiTest extends TestCase
{
    /**
     * Shield anida las casillas de permisos por clase de recurso.
     */
    private const PATIENT_RESOURCE = 'App\Filament\Resources\Patients\PatientResource';

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        DB::purge('pgsql_asistente');
    }

    public function test_crear_rol_con_permisos_desde_la_ui_deja_actor_en_la_bitacora(): void
    {
        $admin = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();

        $this->enTransaccion(function () use ($admin): void {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $permiso = Permission::query()->where('name', 'View:Patient')->firstOrFail();

            $this->actingAs($admin);

            Livewire::test(CreateRole::class)
                ->fillForm([
                    'name' => 'rol_auditoria_ui',
                    'guard_name' => 'web',
                    self::PATIENT_RESOURCE => ['View:Patient'],
                ])
                ->call('create')
                ->assertHasNoFormErrors();

            $rol = Role::query()->where('name', 'rol_auditoria_ui')->firstOrFail();
            $this->assertTrue($rol->hasPermissionTo($permiso));

            $eventoRol = $this->evento('roles', $rol->id, 'INSERT');
            $this->assertSame($admin->id, $eventoRol->actor_user_id);

            $eventoPermiso = $this->evento('role_has_permissions', $rol->id, 'INSERT');
            $this->assertSame($admin->id, $eventoPermiso->actor_user_id);
            $this->assertSame($permiso->id, $eventoPermiso->changed_fields['new']['permission_id']);
        });
    }

    public function test_quitar_permisos_de_un_rol_desde_la_ui_deja_actor_en_la_bitacora(): void
    {
        $admin = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();

        $this->enTransaccion(function () use ($admin): void {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $permiso = Permission::query()->where('name', 'View:Patient')->firstOrFail();

            $rol = Role::create(['name' => 'rol_auditoria_edicion', 'guard_name' => 'web']);
            $rol->syncPermissions([$permiso->id]);

            $this->actingAs($admin);

            Livewire::test(EditRole::class, ['record' => $rol->getRouteKey()])
                ->fillForm([
                    'name' => 'rol_auditoria_edicion',
                    'guard_name' => 'web',
                    self::PATIENT_RESOURCE => [],
                ])
                ->call('save')
                ->assertHasNoFormErrors();

            $this->assertFalse($rol->fresh()->hasPermissionTo($permiso));

            $eventoQuitar = $this->evento('role_has_permissions', $rol->id, 'DELETE');
            $this->assertSame($admin->id, $eventoQuitar->actor_user_id);
            $this->assertSame($permiso->id, $eventoQuitar->changed_fields['previous']['permission_id']);
        });
    }

    private function enTransaccion(callable $prueba): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $prueba();
        } finally {
            $connection->rollBack();
        }
    }

    private function evento(string $entidad, int $id, string $operacion): AuditEvent
    {
        $evento = AuditEvent::query()
            ->where('entity_name', $entidad)
            ->where('entity_id', $id)
            ->where('operation', $operacion)
            ->orderByDesc('id')
            ->first();

        $this->assertNotNull($evento, "Debe existir un evento {$operacion} para {$entidad}#{$id}.");

        return $evento;
    }
}
