<?php

declare(strict_types=1);

namespace Tests\Feature\Pulido;

use App\Filament\Exports\AuditEventExporter;
use App\Filament\Resources\AuditEvents\Pages\ListAuditEvents;
use App\Models\AuditEvent;
use App\Models\User;
use App\Support\Audit\AuditSummary;
use App\Support\Exports\AuditExportRecorder;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * «Resumen de cambios» debe leerse como «campo: antes → después» y nunca
 * exponer contraseñas ni tokens.
 */
class ResumenAuditoriaLegibleTest extends TestCase
{
    public function test_el_detalle_generico_del_trigger_se_muestra_como_campo_antes_despues(): void
    {
        $lineas = AuditSummary::lines([
            'fields' => ['user_id', 'is_active'],
            'previous' => ['user_id' => null, 'is_active' => true],
            'new' => ['user_id' => 7, 'is_active' => false],
            'db_user' => 'sigcm_app',
        ]);

        $this->assertSame([
            'Cuenta de usuario: — → #7',
            'Activo: Sí → No',
        ], $lineas);
        $this->assertStringNotContainsString('db_user', implode(' ', $lineas));
    }

    public function test_la_transicion_de_estado_usa_las_etiquetas_del_enum(): void
    {
        $lineas = AuditSummary::lines([
            'reason' => 'Reprogramación solicitada por el paciente',
            'previous_status' => 'pending',
            'new_status' => 'confirmed',
            'patient_id' => 3,
        ]);

        $this->assertContains('Estado: Pendiente → Confirmada', $lineas);
        $this->assertContains('Motivo: Reprogramación solicitada por el paciente', $lineas);
        $this->assertContains('Paciente: #3', $lineas);
    }

    public function test_el_resumen_nunca_muestra_password_ni_remember_token(): void
    {
        $lineas = AuditSummary::lines([
            'fields' => ['password', 'remember_token', 'name'],
            'previous' => ['password' => '$2y$12$hash-que-no-debe-verse', 'remember_token' => 'token-secreto', 'name' => 'Anterior'],
            'new' => ['password' => '$2y$12$otro-hash', 'remember_token' => 'otro-token', 'name' => 'Nuevo'],
        ]);

        $texto = implode(' ', $lineas);

        $this->assertStringContainsString('Contraseña: ••••', $texto);
        $this->assertStringNotContainsString('$2y$', $texto);
        $this->assertStringNotContainsString('hash-que-no-debe-verse', $texto);
        $this->assertStringNotContainsString('token-secreto', $texto);
        $this->assertStringNotContainsString('otro-token', $texto);
        $this->assertStringNotContainsString('remember_token', $texto);
        $this->assertStringContainsString('Nombre: Anterior → Nuevo', $texto);
    }

    public function test_la_tabla_de_auditoria_muestra_el_resumen_y_no_el_json_crudo(): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $admin = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();

            $evento = AuditEvent::query()->create([
                'actor_user_id' => $admin->id,
                'entity_name' => 'users',
                'entity_id' => 98,
                'operation' => 'UPDATE',
                'changed_fields' => [
                    'fields' => ['name', 'password'],
                    'previous' => ['name' => 'Nombre Anterior', 'password' => '$2y$12$hashviejo'],
                    'new' => ['name' => 'Nombre Nuevo', 'password' => '$2y$12$hashnuevo'],
                    'db_user' => 'sigcm_app',
                ],
                'occurred_at' => '2026-12-02 10:00:00-04:00',
            ]);

            $this->actingAs($admin);

            $component = Livewire::test(ListAuditEvents::class)
                ->assertOk()
                ->assertCanSeeTableRecords([$evento]);

            $component
                ->assertSee('Nombre: Nombre Anterior → Nombre Nuevo')
                ->assertSee('Contraseña: ••••')
                ->assertDontSee('$2y$')
                ->assertDontSee('0: name')
                ->assertDontSee('&quot;fields&quot;', false);

            $html = (string) $component->html();

            // El nombre técnico del campo no debe aparecer como contenido de la celda.
            $this->assertStringNotContainsString('>password<', $html);
            $this->assertStringNotContainsString('0: name', $html);
            $this->assertStringNotContainsString('$2y$', $html);
        } finally {
            $connection->rollBack();
        }
    }

    public function test_el_evento_export_se_muestra_legible_en_la_bitacora(): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $admin = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();
            $this->actingAs($admin);

            $export = Export::query()->create([
                'user_id' => $admin->id,
                'exporter' => AuditEventExporter::class,
                'file_disk' => 'local',
                'file_name' => 'auditoria.xlsx',
                'total_rows' => 98,
                'successful_rows' => 98,
                'completed_at' => now(),
            ]);

            AuditExportRecorder::register($export);

            $evento = AuditEvent::query()
                ->where('entity_name', AuditExportRecorder::EXPORTED_ENTITY)
                ->where('entity_id', $export->getKey())
                ->firstOrFail();

            $this->assertSame(AuditExportRecorder::OPERATION, $evento->operation);

            $lineas = AuditSummary::lines($evento->changed_fields);

            $this->assertSame(['Exportación de Bitácora · 98 filas'], $lineas);

            $resumen = AuditSummary::inline($evento->changed_fields);

            $this->assertStringNotContainsString('row_count', $resumen);
            $this->assertStringNotContainsString('exported_entity', $resumen);
            $this->assertStringNotContainsString('audit_events', $resumen);

            // La tabla de auditoría también lo renderiza legible.
            $this->get('/admin/audit-events')
                ->assertOk()
                ->assertSee('Exportación de Bitácora · 98 filas')
                ->assertDontSee('row_count');
        } finally {
            $connection->rollBack();
        }
    }

    public function test_el_evento_export_usa_el_singular_cuando_hay_una_fila(): void
    {
        $lineas = AuditSummary::lines([
            'exported_entity' => 'audit_events',
            'row_count' => 1,
        ]);

        $this->assertSame(['Exportación de Bitácora · 1 fila'], $lineas);
    }

    public function test_el_actor_del_sistema_y_los_booleanos_salen_en_espanol(): void
    {
        $lineas = AuditSummary::lines([
            'system_actor' => true,
            'db_user' => 'sigcm_app',
        ]);

        $this->assertSame(['Actor del sistema: Sí'], $lineas);
        $this->assertStringNotContainsString('system actor', implode(' ', $lineas));
        $this->assertStringNotContainsString('sigcm_app', implode(' ', $lineas));
    }

    public function test_el_evento_real_del_trigger_de_agenda_muestra_las_fechas_del_rango_en_d_m_y_h_i(): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            // Genera el evento con el trigger real: un UPDATE de inicio/fin en una
            // cita deja previous_start/new_start/previous_end/new_end en ISO.
            $cita = DB::table('appointments')->orderBy('id')->first();
            $this->assertNotNull($cita);

            DB::table('appointments')->where('id', $cita->id)->update([
                'starts_at' => '2026-12-01 19:00:00+00',
                'ends_at' => '2026-12-01 19:30:00+00',
                'status' => 'expired',
            ]);

            $payload = DB::table('audit_events')
                ->where('entity_name', 'appointments')
                ->where('entity_id', $cita->id)
                ->whereRaw("jsonb_exists(changed_fields, 'new_start')")
                ->orderByDesc('id')
                ->value('changed_fields');

            $this->assertIsString($payload);

            $decoded = json_decode($payload, true);
            $this->assertIsArray($decoded);
            $this->assertArrayHasKey('new_start', $decoded);
            $this->assertStringContainsString('T', (string) $decoded['new_start'], 'El trigger debe guardar ISO.');

            $lineas = AuditSummary::lines($payload);
            $texto = implode(' | ', $lineas);

            // 19:00 UTC son las 15:00 en La Paz.
            $this->assertContains('Nuevo inicio: 01/12/2026 15:00', $lineas);
            $this->assertContains('Nuevo fin: 01/12/2026 15:30', $lineas);
            $this->assertStringContainsString('Inicio anterior:', $texto);
            $this->assertStringContainsString('Fin anterior:', $texto);

            $this->assertStringNotContainsString('T15:00:00', $texto);
            $this->assertStringNotContainsString('2026-12-01T', $texto);
            $this->assertStringNotContainsString('+00:00', $texto);
        } finally {
            $connection->rollBack();
        }
    }

    public function test_el_payload_del_trigger_se_muestra_legible_aunque_no_haya_nombres(): void
    {
        // Copia literal del JSONB que emite fn_auditoria_citas (ver sql/02).
        $payload = '{"db_user": "postgres", "new_end": "2026-12-01T19:30:00+00:00",'
            .' "new_start": "2026-12-01T19:00:00+00:00", "new_status": "expired",'
            .' "previous_end": "2026-10-05T14:00:00+00:00", "system_actor": false,'
            .' "previous_start": "2026-10-05T13:00:00+00:00", "previous_status": "completed"}';

        $lineas = AuditSummary::lines($payload);

        $this->assertContains('Nuevo inicio: 01/12/2026 15:00', $lineas);
        $this->assertContains('Estado: Completada → Vencida', $lineas);
        $this->assertContains('Actor del sistema: No', $lineas);
        $this->assertStringNotContainsString('T15:00:00', implode(' ', $lineas));
    }

    public function test_los_ids_muestran_el_nombre_legible_cuando_el_evento_lo_trae(): void
    {
        $lineas = AuditSummary::lines([
            'fields' => ['user_id', 'doctor_id'],
            'previous' => ['user_id' => 3, 'doctor_id' => 5],
            'new' => ['user_id' => 7, 'doctor_id' => 5],
            'user_name' => 'Ana Pérez',
        ]);

        $this->assertContains('Cuenta de usuario: #3 → #7 · Ana Pérez', $lineas);
        // Sin nombre en el evento el id sigue siendo legible por sí solo.
        $this->assertContains('Médico: #5', $lineas);
        $this->assertStringNotContainsString('user_name', implode(' ', $lineas));
    }

    public function test_los_campos_datetime_se_muestran_en_d_m_y_h_i_de_la_paz(): void
    {
        $lineas = AuditSummary::lines([
            'fields' => ['starts_at', 'ends_at', 'email_verified_at'],
            'previous' => [
                'starts_at' => '2026-12-03T09:00:00-04:00',
                'ends_at' => '2026-12-03T09:30:00-04:00',
                'email_verified_at' => null,
            ],
            'new' => [
                'starts_at' => '2026-12-04T14:15:00-04:00',
                'ends_at' => '2026-12-04T18:45:00Z',
                'email_verified_at' => '2026-12-01T23:30:00+00:00',
            ],
        ]);

        $this->assertContains('Inicio: 03/12/2026 09:00 → 04/12/2026 14:15', $lineas);
        // 18:45 UTC es 14:45 en La Paz.
        $this->assertContains('Fin: 03/12/2026 09:30 → 04/12/2026 14:45', $lineas);
        $this->assertContains('Correo verificado el: — → 01/12/2026 19:30', $lineas);

        $texto = implode(' ', $lineas);

        $this->assertStringNotContainsString('T09:00', $texto);
        $this->assertStringNotContainsString('2026-12-04', $texto);
        $this->assertStringNotContainsString('Z', $texto);
    }

    public function test_una_fecha_sin_hora_conserva_el_formato_de_fecha(): void
    {
        $lineas = AuditSummary::lines([
            'birth_date' => '1990-05-17',
        ]);

        $this->assertSame(['Fecha de nacimiento: 17/05/1990'], $lineas);
    }

    public function test_la_bitacora_renderiza_listas_legibles_y_no_json_crudo(): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $admin = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();

            AuditEvent::query()->create([
                'actor_user_id' => $admin->id,
                'entity_name' => 'users',
                'entity_id' => 99,
                'operation' => 'UPDATE',
                'changed_fields' => [
                    'fields' => ['is_active'],
                    'previous' => ['is_active' => true],
                    'new' => ['is_active' => false],
                    'db_user' => 'sigcm_app',
                ],
                'occurred_at' => '2026-12-02 09:15:00-04:00',
            ]);

            $respuesta = $this->actingAs($admin)->get('/admin/bitacora-auditoria')->assertOk();

            $respuesta->assertSee('Activo: Sí → No');
            $respuesta->assertDontSee('&quot;fields&quot;', false);
            $respuesta->assertDontSee('db_user');
        } finally {
            $connection->rollBack();
        }
    }

    public function test_el_detalle_del_evento_muestra_el_resumen_legible(): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $admin = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();

            $evento = AuditEvent::query()->create([
                'actor_user_id' => $admin->id,
                'entity_name' => 'patients',
                'entity_id' => 1,
                'operation' => 'UPDATE',
                'changed_fields' => ['phone' => '70000000'],
                'occurred_at' => '2026-12-02 09:15:00-04:00',
            ]);

            $this->actingAs($admin)
                ->get("/admin/audit-events/{$evento->getKey()}")
                ->assertOk()
                ->assertSee('Teléfono: 70000000');
        } finally {
            $connection->rollBack();
        }
    }
}
