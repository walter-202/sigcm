<?php

declare(strict_types=1);

namespace Tests\Feature\Auditoria;

use App\Models\AuditEvent;
use App\Models\CarePlan;
use App\Models\CarePlanActivity;
use App\Models\ClinicalObservation;
use App\Models\ClinicalOrder;
use App\Models\ConsultationDiagnosis;
use App\Models\Doctor;
use App\Models\FollowUpPlan;
use App\Models\PatientMedication;
use App\Models\Referral;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class BitacoraCoberturaAuditoriaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        DB::purge('pgsql_asistente');
    }

    public function test_medicacion_habitual_y_ordenes_clinicas_registran_actor(): void
    {
        $medico = $this->usuario('medico@sigcm.local');

        $this->enTransaccion(function () use ($medico): void {
            $this->actingAs($medico);

            $medicacion = PatientMedication::factory()->create();
            $this->assertEvento('patient_medications', $medicacion->id, 'INSERT', $medico->id);

            $medicacion->update(['status' => 'stopped']);
            $this->assertEvento('patient_medications', $medicacion->id, 'UPDATE', $medico->id);

            $orden = ClinicalOrder::factory()->create();
            $this->assertEvento('clinical_orders', $orden->id, 'INSERT', $medico->id);

            $orden->update(['status' => 'completed']);
            $this->assertEvento('clinical_orders', $orden->id, 'UPDATE', $medico->id);

            $interconsulta = Referral::factory()->create();
            $this->assertEvento('referrals', $interconsulta->id, 'INSERT', $medico->id);

            $seguimiento = FollowUpPlan::factory()->create();
            $this->assertEvento('follow_up_plans', $seguimiento->id, 'INSERT', $medico->id);

            $plan = CarePlan::factory()->create();
            $this->assertEvento('care_plans', $plan->id, 'INSERT', $medico->id);

            $actividad = CarePlanActivity::factory()->create(['care_plan_id' => $plan->id]);
            $this->assertEvento('care_plan_activities', $actividad->id, 'INSERT', $medico->id);

            $observacion = ClinicalObservation::factory()->create();
            $this->assertEvento('clinical_observations', $observacion->id, 'INSERT', $medico->id);

            $diagnostico = ConsultationDiagnosis::factory()->create();
            $this->assertEvento('consultation_diagnoses', $diagnostico->id, 'INSERT', $medico->id);
        });
    }

    public function test_usuarios_y_medicos_dejan_actor_y_no_filtran_contrasenas(): void
    {
        $admin = $this->usuario('admin@sigcm.local');

        $this->enTransaccion(function () use ($admin): void {
            $this->actingAs($admin);

            $nuevo = User::factory()->create(['name' => 'Usuario de Prueba Auditoría']);
            $this->assertEvento('users', $nuevo->id, 'INSERT', $admin->id);

            $nuevo->update(['is_active' => false]);
            $this->assertEvento('users', $nuevo->id, 'UPDATE', $admin->id);

            $nuevo->update(['password' => 'NuevaClaveSegura2026!']);
            $eventoPassword = $this->evento('users', $nuevo->id, 'UPDATE');
            $this->assertContains('password', $eventoPassword->changed_fields['fields']);
            $this->assertArrayNotHasKey('password', $eventoPassword->changed_fields['new']);

            $this->assertNoSeFiltranSecretos();

            $medico = Doctor::factory()->create();
            $this->assertEvento('doctors', $medico->id, 'INSERT', $admin->id);

            $otroUsuario = User::factory()->create();
            $medico->update(['user_id' => $otroUsuario->id]);
            $eventoDoctor = $this->evento('doctors', $medico->id, 'UPDATE');
            $this->assertContains('user_id', $eventoDoctor->changed_fields['fields']);
            $this->assertSame($otroUsuario->id, $eventoDoctor->changed_fields['new']['user_id']);
        });
    }

    public function test_cambios_de_rol_y_permisos_generan_evento_con_actor(): void
    {
        $admin = $this->usuario('admin@sigcm.local');

        $this->enTransaccion(function () use ($admin): void {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->actingAs($admin);

            $rol = Role::create(['name' => 'auditor_prueba', 'guard_name' => 'web']);
            $this->assertEvento('roles', $rol->id, 'INSERT', $admin->id);

            $permiso = Permission::firstOrCreate(['name' => 'View:Patient', 'guard_name' => 'web']);
            $rol->syncPermissions([$permiso->id]);

            $eventoPermiso = $this->evento('role_has_permissions', $rol->id, 'INSERT');
            $this->assertSame($admin->id, $eventoPermiso->actor_user_id);
            $this->assertSame($permiso->id, $eventoPermiso->changed_fields['new']['permission_id']);

            $usuario = User::factory()->create();
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $usuario->assignRole($rol);

            $eventoRol = $this->evento('model_has_roles', $usuario->id, 'INSERT');
            $this->assertSame($admin->id, $eventoRol->actor_user_id);
            $this->assertSame($rol->id, $eventoRol->changed_fields['new']['role_id']);

            $usuario->removeRole($rol);
            $eventoQuitar = $this->evento('model_has_roles', $usuario->id, 'DELETE');
            $this->assertSame($admin->id, $eventoQuitar->actor_user_id);
            $this->assertSame($rol->id, $eventoQuitar->changed_fields['previous']['role_id']);
        });
    }

    public function test_un_cambio_sin_columnas_relevantes_no_ensucia_la_bitacora(): void
    {
        $medico = $this->usuario('medico@sigcm.local');

        $this->enTransaccion(function () use ($medico): void {
            $this->actingAs($medico);

            $medicacion = PatientMedication::factory()->create();
            $eventosPrevios = AuditEvent::query()->where('entity_name', 'patient_medications')->count();

            // Un UPDATE que reescribe los mismos valores no debe generar ruido en la bitácora.
            DB::connection('pgsql')->table('patient_medications')
                ->where('id', $medicacion->id)
                ->update(['status' => $medicacion->status, 'dose' => $medicacion->dose]);

            $this->assertSame(
                $eventosPrevios,
                AuditEvent::query()->where('entity_name', 'patient_medications')->count()
            );
        });
    }

    private function usuario(string $email): User
    {
        return User::query()->where('email', $email)->firstOrFail();
    }

    /**
     * @param  callable(): void  $prueba
     */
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

    private function assertEvento(string $entidad, int $id, string $operacion, int $actorId): void
    {
        $this->assertSame($actorId, $this->evento($entidad, $id, $operacion)->actor_user_id);
    }

    private function assertNoSeFiltranSecretos(): void
    {
        $eventos = DB::connection('pgsql')
            ->table('audit_events')
            ->whereIn('entity_name', ['users', 'doctors'])
            ->pluck('changed_fields');

        foreach ($eventos as $evento) {
            $contenido = (string) $evento;

            $this->assertStringNotContainsString('$2y$', $contenido);
            $this->assertStringNotContainsString('argon2', $contenido);
            $this->assertStringNotContainsString('remember_token', $contenido);
        }
    }
}
