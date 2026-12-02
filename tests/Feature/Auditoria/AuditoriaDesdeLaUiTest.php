<?php

declare(strict_types=1);

namespace Tests\Feature\Auditoria;

use App\Filament\Resources\Patients\Pages\ViewPatient;
use App\Filament\Resources\Patients\RelationManagers\MedicationsRelationManager;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Models\AuditEvent;
use App\Models\Patient;
use App\Models\PatientMedication;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Cubre los caminos reales de la UI que el issue #8 reporta como sin bitácora:
 * registrar medicación habitual y dar de alta un usuario con rol.
 */
class AuditoriaDesdeLaUiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        DB::purge('pgsql_asistente');
    }

    public function test_registrar_medicacion_habitual_desde_la_ficha_del_paciente_queda_en_la_bitacora(): void
    {
        $medico = User::query()->where('email', 'medico@sigcm.local')->firstOrFail();

        $this->enTransaccion(function () use ($medico): void {
            $patient = Patient::factory()->create();

            $this->actingAs($medico);

            Livewire::test(MedicationsRelationManager::class, [
                'ownerRecord' => $patient,
                'pageClass' => ViewPatient::class,
            ])
                ->callTableAction('create', data: [
                    'medication_name' => 'Enalapril 10 mg',
                    'dose' => '1 comprimido',
                    'frequency' => 'Cada 24 horas',
                    'status' => 'active',
                    'source' => 'patient_report',
                ])
                ->assertHasNoTableActionErrors();

            $medicacion = PatientMedication::query()
                ->where('patient_id', $patient->id)
                ->where('medication_name', 'Enalapril 10 mg')
                ->firstOrFail();

            $evento = $this->evento('patient_medications', $medicacion->id, 'INSERT');
            $this->assertSame($medico->id, $evento->actor_user_id);
        });
    }

    public function test_alta_de_usuario_con_rol_desde_la_ui_deja_actor_en_bitacora(): void
    {
        $admin = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();

        $this->enTransaccion(function () use ($admin): void {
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

            $eventoUsuario = $this->evento('users', $usuario->id, 'INSERT');
            $this->assertSame($admin->id, $eventoUsuario->actor_user_id);
            $this->assertStringNotContainsString('$2y$', (string) json_encode($eventoUsuario->changed_fields));

            $eventoRol = $this->evento('model_has_roles', $usuario->id, 'INSERT');
            $this->assertSame($admin->id, $eventoRol->actor_user_id);
            $this->assertSame($rol->id, $eventoRol->changed_fields['new']['role_id']);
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
