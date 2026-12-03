<?php

declare(strict_types=1);

namespace Tests\Feature\Pacientes;

use App\Filament\Resources\Patients\Pages\EditPatient;
use App\Filament\Resources\Patients\Pages\ViewPatient;
use App\Filament\Resources\Patients\Widgets\PatientSummaryWidget;
use App\Models\AuditEvent;
use App\Models\Patient;
use App\Models\User;
use App\Support\Audit\AuditSummary;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Correcciones de la revisión del PR #86:
 * el paciente histórico se puede editar, el rollback no rompe la auditoría y el
 * consentimiento refresca la ficha sin recargar la página.
 */
class CorreccionesFichaPacienteTest extends TestCase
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

    public function test_editar_un_paciente_con_celular_historico_invalido_guarda_sin_error(): void
    {
        $this->enTransaccion(function (): void {
            $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $this->actingAs($recepcion);

            // Fila histórica: se creó antes de la regla, con formato viejo y espacio.
            $paciente = $this->pacienteHistorico('+591 71548210');
            $nuevoNombre = 'Nombre Corregido '.uniqid();

            $paciente->update(['first_names' => $nuevoNombre]);

            $this->assertSame($nuevoNombre, $paciente->fresh()->first_names);
            // El celular viejo se conserva: no se inventa un valor.
            $this->assertSame('+591 71548210', $paciente->fresh()->phone);
        });
    }

    public function test_editar_en_el_formulario_normaliza_el_celular_historico(): void
    {
        $this->enTransaccion(function (): void {
            $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $this->actingAs($recepcion);

            $paciente = $this->pacienteHistorico('+591 71548210');

            Livewire::test(EditPatient::class, ['record' => $paciente->getRouteKey()])
                ->fillForm(['first_names' => 'María Renombrada'])
                ->call('save')
                ->assertHasNoFormErrors();

            $paciente->refresh();

            $this->assertSame('María Renombrada', $paciente->first_names);
            // Al guardar desde la ficha el celular queda normalizado.
            $this->assertSame('+59171548210', $paciente->phone);
        });
    }

    /**
     * Crea una fila como existiría en una base anterior a la regla: desactiva el
     * trigger de validación solo para el INSERT y lo vuelve a habilitar.
     */
    private function pacienteHistorico(string $phone): Patient
    {
        $connection = DB::connection('pgsql');

        $connection->statement('ALTER TABLE patients DISABLE TRIGGER trg_validar_datos_paciente');

        try {
            $paciente = Patient::factory()->create(['phone' => $phone]);
        } finally {
            $connection->statement('ALTER TABLE patients ENABLE TRIGGER trg_validar_datos_paciente');
        }

        return $paciente;
    }

    public function test_el_trigger_sigue_rechazando_celulares_invalidos_en_altas(): void
    {
        $this->enTransaccion(function (): void {
            $this->expectException(QueryException::class);

            DB::table('patients')->insert([
                'first_names' => 'Sin',
                'last_names' => 'Formato',
                'document_type' => 'CI',
                'document_number' => '12345678',
                'phone' => '71234567',
            ]);
        });
    }

    public function test_el_trigger_rechaza_un_documento_invalido_en_altas(): void
    {
        $this->enTransaccion(function (): void {
            $this->expectException(QueryException::class);

            DB::table('patients')->insert([
                'first_names' => 'Doc',
                'last_names' => 'Invalido',
                'document_type' => 'CI',
                'document_number' => '12',
                'phone' => '+59171234567',
            ]);
        });
    }

    public function test_el_rollback_restaura_la_auditoria_de_pacientes(): void
    {
        // migrate:fresh ya aplicó esta migración; se prueba el ciclo completo
        // sobre la misma base de pruebas y se vuelve a aplicar al final.
        $migracion = 'database/migrations/2026_12_03_100000_completar_ficha_paciente_obligatorios.php';

        Artisan::call('migrate:rollback', ['--path' => $migracion, '--force' => true]);
        Artisan::call('migrate', ['--path' => $migracion, '--force' => true]);

        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $this->actingAs($recepcion);

            $paciente = Patient::query()->orderBy('id')->firstOrFail();
            $paciente->update(['first_names' => 'Auditoría Tras Rollback']);

            $evento = AuditEvent::query()
                ->where('entity_name', 'patients')
                ->where('entity_id', $paciente->id)
                ->orderByDesc('id')
                ->first();

            $this->assertNotNull($evento, 'La auditoría debe seguir funcionando tras migrate → rollback → migrate.');
            $this->assertSame($recepcion->getKey(), $evento->actor_user_id);
        } finally {
            $connection->rollBack();
        }
    }

    public function test_el_consentimiento_refresca_la_ficha_sin_recargar(): void
    {
        $this->enTransaccion(function (): void {
            $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $this->actingAs($recepcion);

            $paciente = Patient::factory()->create();
            $fechaEsperada = now()->format('d/m/Y H:i');

            $componente = Livewire::test(ViewPatient::class, ['record' => $paciente->getRouteKey()])
                ->assertActionVisible('registrarConsentimiento')
                ->callAction('registrarConsentimiento')
                ->assertNotified(__('sigcm.patients.consent.registered_title'));

            // El componente recarga el registro: ya no necesita otro render para
            // verlo, y la acción desaparece en la misma respuesta.
            $registro = $componente->instance()->getRecord();

            $this->assertTrue($registro->hasPrivacyConsent());
            $this->assertSame($recepcion->getKey(), $registro->privacy_consent_by_user_id);

            $componente->assertActionHidden('registrarConsentimiento');

            // El campo deshabilitado se rellenó en la misma respuesta: muestra la
            // fecha y el usuario, no el texto de «todavía no registró».
            $texto = (string) $componente->get('data.privacy_consent_summary');

            $this->assertStringContainsString($fechaEsperada, $texto);
            $this->assertStringContainsString($recepcion->name, $texto);
            $this->assertStringNotContainsString(__('sigcm.patients.form.consent_missing'), $texto);
        });
    }

    public function test_el_resumen_del_paciente_muestra_el_consentimiento_registrado(): void
    {
        $this->enTransaccion(function (): void {
            $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $this->actingAs($recepcion);

            $paciente = Patient::factory()->create();

            $componente = Livewire::test(PatientSummaryWidget::class, ['record' => $paciente])
                ->assertSee(__('sigcm.patients.form.consent_missing'));

            $paciente->forceFill([
                'privacy_consent_at' => now(),
                'privacy_consent_by_user_id' => $recepcion->getKey(),
            ])->save();

            $fecha = $paciente->privacy_consent_at->format('d/m/Y H:i');

            // El evento que emite la ficha tras registrar el consentimiento
            // recarga el registro del widget sin recargar la página.
            $componente
                ->call('refreshPatient', $paciente->getKey())
                ->assertSee($fecha)
                ->assertSee($recepcion->name)
                ->assertDontSee(__('sigcm.patients.form.consent_missing'));
        });
    }

    public function test_la_ficha_avisa_al_resumen_para_que_repinte_el_consentimiento(): void
    {
        $this->enTransaccion(function (): void {
            $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $this->actingAs($recepcion);

            $paciente = Patient::factory()->create();

            Livewire::test(ViewPatient::class, ['record' => $paciente->getRouteKey()])
                ->callAction('registrarConsentimiento')
                // El resumen es un widget anidado: sin este aviso no se repinta.
                ->assertDispatched('patient-record-updated', patientId: $paciente->getKey());
        });
    }

    public function test_el_widget_ignora_eventos_de_otro_paciente(): void
    {
        $this->enTransaccion(function (): void {
            $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $this->actingAs($recepcion);

            $paciente = Patient::factory()->create();
            $otro = Patient::factory()->create();

            $componente = Livewire::test(PatientSummaryWidget::class, ['record' => $paciente]);
            $componente->call('refreshPatient', $otro->getKey());

            $this->assertSame($paciente->getKey(), $componente->instance()->record?->getKey());
        });
    }

    public function test_la_cabecera_y_el_resumen_muestran_el_sexo(): void
    {
        $this->enTransaccion(function (): void {
            $medico = User::query()->where('email', 'medico@sigcm.local')->firstOrFail();
            $this->actingAs($medico);

            $paciente = Patient::factory()->create([
                'birth_date' => now()->subYears(40)->subDay()->toDateString(),
                'sex' => 'F',
            ]);

            Livewire::test(ViewPatient::class, ['record' => $paciente->getRouteKey()])
                ->assertOk()
                ->assertSee('Femenino')
                ->assertSee('40 años');
        });
    }

    public function test_las_reglas_de_validacion_tienen_mensajes_en_espanol(): void
    {
        // Ninguna regla debe caer en la clave cruda «validation.<regla>».
        foreach (['required', 'email', 'unique', 'max.string', 'min.string', 'regex', 'date', 'after', 'confirmed', 'numeric', 'integer', 'boolean', 'exists', 'in', 'url', 'timezone'] as $regla) {
            $clave = "validation.{$regla}";

            $this->assertTrue(
                trans()->has($clave, 'es'),
                "Falta el mensaje en español para {$clave}.",
            );
            $this->assertNotSame($clave, __($clave), "La regla {$clave} no está traducida.");
        }

        $this->assertSame('El formato del campo celular no es válido.', __('validation.regex', ['attribute' => __('validation.attributes.phone')]));
    }

    public function test_la_bitacora_traduce_la_entidad_settings(): void
    {
        $this->assertSame('Ajustes del sistema', __('sigcm.audit.entities.settings'));

        $lineas = AuditSummary::lines(['row_count' => 1]);

        $this->assertNotEmpty($lineas);
    }

    /**
     * @param  callable(): void  $callback
     */
    private function enTransaccion(callable $callback): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $callback();
        } finally {
            $connection->rollBack();
        }
    }
}
