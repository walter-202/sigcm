<?php

declare(strict_types=1);

namespace Tests\Feature\Auditoria;

use App\Filament\Resources\Users\Pages\CreateUser;
use App\Models\AuditEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AuditoriaUsuariosYRolesUiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
    }

    public function test_alta_de_usuario_con_rol_desde_la_ui_deja_actor_en_bitacora(): void
    {
        $admin = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $rol = Role::query()->where('name', 'recepcion')->firstOrFail();

            $this->actingAs($admin);

            Livewire::test(CreateUser::class)
                ->fillForm([
                    'name' => 'Usuario Nuevo Auditoría',
                    'email' => 'usuario.auditoria@sigcm.local',
                    'password' => 'ClaveSegura2026!',
                    'password_confirmation' => 'ClaveSegura2026!',
                    'is_active' => true,
                    'roles' => [$rol->id],
                ])
                ->call('create')
                ->assertHasNoFormErrors();

            $usuario = User::query()->where('email', 'usuario.auditoria@sigcm.local')->firstOrFail();

            $eventoUsuario = AuditEvent::query()
                ->where('entity_name', 'users')
                ->where('entity_id', $usuario->id)
                ->where('operation', 'INSERT')
                ->first();

            $this->assertNotNull($eventoUsuario);
            $this->assertSame($admin->id, $eventoUsuario->actor_user_id);
            $this->assertStringNotContainsString('$2y$', (string) json_encode($eventoUsuario->changed_fields));

            $eventoRol = AuditEvent::query()
                ->where('entity_name', 'model_has_roles')
                ->where('entity_id', $usuario->id)
                ->where('operation', 'INSERT')
                ->first();

            $this->assertNotNull($eventoRol, 'Asignar rol al crear el usuario debe quedar auditado.');
            $this->assertSame($admin->id, $eventoRol->actor_user_id);
            $this->assertSame($rol->id, $eventoRol->changed_fields['new']['role_id']);
        } finally {
            $connection->rollBack();
        }
    }
}
