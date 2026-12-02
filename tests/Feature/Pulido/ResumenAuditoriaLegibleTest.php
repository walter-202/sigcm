<?php

declare(strict_types=1);

namespace Tests\Feature\Pulido;

use App\Filament\Resources\AuditEvents\Pages\ListAuditEvents;
use App\Models\AuditEvent;
use App\Models\User;
use App\Support\Audit\AuditSummary;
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
            'Cuenta de usuario: — → 7',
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
        $this->assertContains('Paciente: 3', $lineas);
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
