<?php

declare(strict_types=1);

namespace Tests\Feature\Pacientes;

use App\Enums\RoleLabel;
use App\Filament\Resources\AuditEvents\Pages\ViewAuditEvent;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Models\AuditEvent;
use App\Models\Patient;
use App\Models\User;
use App\Support\Audit\AuditSummary;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Menores de la Ola 1 que quedaron pendientes: filtro EXPORT, resumen de una
 * reprogramación sin línea de estado redundante, tooltip con el resumen
 * completo, título de la vista de auditoría y etiquetas de rol con tilde.
 */
class MenoresAuditoriaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        DB::purge('pgsql_asistente');
    }

    protected function tearDown(): void
    {
        DB::purge('pgsql');
        DB::purge('pgsql_asistente');

        parent::tearDown();
    }

    public function test_una_reprogramacion_no_repite_el_estado_cuando_no_cambio(): void
    {
        $lineas = AuditSummary::lines([
            'previous_status' => 'pending',
            'new_status' => 'pending',
            'previous_start' => '2026-12-01T13:00:00+00:00',
            'new_start' => '2026-12-01T19:00:00+00:00',
            'previous_end' => '2026-12-01T13:30:00+00:00',
            'new_end' => '2026-12-01T19:30:00+00:00',
            'system_actor' => false,
            'db_user' => 'postgres',
        ]);

        $texto = implode(' | ', $lineas);

        $this->assertStringNotContainsString('Pendiente → Pendiente', $texto);
        // El estado se muestra una sola vez y las fechas sí cambian.
        $this->assertContains('Estado: Pendiente', $lineas);
        $this->assertContains('Nuevo inicio: 01/12/2026 15:00', $lineas);
        $this->assertContains('Inicio anterior: 01/12/2026 09:00', $lineas);
    }

    public function test_una_transicion_real_sigue_mostrando_antes_y_despues(): void
    {
        $lineas = AuditSummary::lines([
            'previous_status' => 'confirmed',
            'new_status' => 'checked_in',
        ]);

        $this->assertContains('Estado: Confirmada → En sala', $lineas);
    }

    public function test_el_filtro_de_operacion_incluye_export(): void
    {
        $fuente = (string) file_get_contents(
            base_path('app/Filament/Resources/AuditEvents/Tables/AuditEventsTable.php')
        );

        $this->assertMatchesRegularExpression("/'EXPORT'\s*=>\s*'EXPORT'/", $fuente);
    }

    public function test_la_tabla_de_bitacora_ofrece_el_resumen_completo_en_tooltip(): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $admin = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();
            $this->actingAs($admin);

            $evento = AuditEvent::query()->create([
                'actor_user_id' => $admin->id,
                'entity_name' => 'patients',
                'entity_id' => 1,
                'operation' => 'UPDATE',
                'changed_fields' => [
                    'fields' => ['phone', 'address'],
                    'previous' => ['phone' => '+59170000000', 'address' => 'Calle 1'],
                    'new' => ['phone' => '+59171111111', 'address' => 'Avenida 2 con calle larga 1234, zona sur'],
                    'db_user' => 'postgres',
                ],
                'occurred_at' => now(),
            ]);

            $resumen = AuditSummary::inline($evento->changed_fields);

            // El tooltip cubre el resumen entero aunque la celda se recorte.
            $this->assertGreaterThan(60, mb_strlen($resumen));
            $this->assertStringContainsString('Avenida 2', $resumen);

            $this->get('/admin/audit-events')
                ->assertOk()
                ->assertSee('Avenida 2', false);
        } finally {
            $connection->rollBack();
        }
    }

    public function test_el_titulo_de_la_vista_de_auditoria_usa_mayuscula_de_oracion(): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $admin = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();
            $this->actingAs($admin);

            $evento = AuditEvent::query()->orderBy('id')->firstOrFail();

            $componente = Livewire::test(ViewAuditEvent::class, ['record' => $evento->getRouteKey()]);
            $titulo = (string) $componente->instance()->getTitle();

            $this->assertSame('Ver evento de auditoría', $titulo);
            $this->assertStringNotContainsString('Evento De Auditoría', $titulo);
        } finally {
            $connection->rollBack();
        }
    }

    public function test_las_etiquetas_de_rol_llevan_tilde_sin_renombrar_el_rol(): void
    {
        $this->assertSame('Médico', RoleLabel::labelFor('medico'));
        $this->assertSame('Recepción', RoleLabel::labelFor('recepcion'));
        $this->assertSame('Superadministrador', RoleLabel::labelFor('super_admin'));
        // Un rol personalizado conserva su nombre.
        $this->assertSame('auditor_externo', RoleLabel::labelFor('auditor_externo'));

        // El nombre técnico en base no cambia: Shield y las policies dependen de él.
        $this->assertDatabaseHas('roles', ['name' => 'medico']);
        $this->assertDatabaseHas('roles', ['name' => 'recepcion']);
    }

    public function test_la_tabla_de_usuarios_muestra_los_roles_con_tilde(): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $admin = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();
            $this->actingAs($admin);

            $this->get('/admin/users')
                ->assertOk()
                ->assertSee('Superadministrador')
                // El nombre técnico no se muestra crudo ni en la tabla ni en el filtro.
                ->assertDontSee('>super_admin<', false);
        } finally {
            $connection->rollBack();
        }
    }

    public function test_la_ficha_de_usuario_muestra_el_rol_con_tilde(): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $admin = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();
            $this->actingAs($admin);

            Livewire::test(ViewUser::class, ['record' => $admin->getRouteKey()])
                ->assertOk()
                ->assertSee('Superadministrador');
        } finally {
            $connection->rollBack();
        }
    }

    public function test_la_auditoria_de_pacientes_cubre_las_columnas_nuevas(): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $this->actingAs($recepcion);

            $paciente = Patient::factory()->create(['sex' => 'NO_INFORMADO']);

            $paciente->update([
                'sex' => 'F',
                'address' => 'Zona Central 100',
                'emergency_contact_name' => 'María Quispe',
                'emergency_contact_phone' => '+59170001111',
            ]);

            $evento = AuditEvent::query()
                ->where('entity_name', 'patients')
                ->where('entity_id', $paciente->id)
                ->where('operation', 'UPDATE')
                ->orderByDesc('id')
                ->first();

            $this->assertNotNull($evento, 'El trigger debe auditar los cambios de la ficha.');

            $lineas = AuditSummary::lines($evento->changed_fields);
            $texto = implode(' | ', $lineas);

            $this->assertStringContainsString('Sexo', $texto);
            $this->assertStringContainsString('Dirección', $texto);
            $this->assertStringContainsString('María Quispe', $texto);
            $this->assertStringContainsString('+59170001111', $texto);
        } finally {
            $connection->rollBack();
        }
    }

    public function test_el_consentimiento_queda_auditado_con_su_usuario(): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $this->actingAs($recepcion);

            $paciente = Patient::factory()->create();

            $paciente->forceFill([
                'privacy_consent_at' => now(),
                'privacy_consent_by_user_id' => $recepcion->getKey(),
            ])->save();

            $evento = AuditEvent::query()
                ->where('entity_name', 'patients')
                ->where('entity_id', $paciente->id)
                ->where('operation', 'UPDATE')
                ->orderByDesc('id')
                ->first();

            $this->assertNotNull($evento);
            $this->assertSame($recepcion->getKey(), $evento->actor_user_id);

            $texto = implode(' | ', AuditSummary::lines($evento->changed_fields));

            $this->assertStringContainsString('Consentimiento de datos', $texto);
        } finally {
            $connection->rollBack();
        }
    }
}
