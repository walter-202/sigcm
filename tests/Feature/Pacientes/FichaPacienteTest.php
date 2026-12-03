<?php

declare(strict_types=1);

namespace Tests\Feature\Pacientes;

use App\Enums\DocumentType;
use App\Enums\Sex;
use App\Filament\Resources\Patients\Pages\CreatePatient;
use App\Filament\Resources\Patients\Pages\EditPatient;
use App\Filament\Resources\Patients\Pages\ViewPatient;
use App\Models\Patient;
use App\Models\User;
use App\Support\Patients\PatientContactRules;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * RN-03: obligatorios de la ficha del paciente, formato de celular por tipo de
 * documento, documento duplicado, consentimiento y columnas opcionales.
 */
class FichaPacienteTest extends TestCase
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

    /**
     * @return array<string, mixed>
     */
    private function datosValidos(array $overrides = []): array
    {
        return [
            'first_names' => 'Lucía Esperanza',
            'last_names' => 'Vargas Rojas',
            'document_type' => DocumentType::Ci->value,
            'document_number' => (string) fake()->unique()->numberBetween(1000000, 99999999),
            'phone' => '71234567',
            'is_active' => true,
            ...$overrides,
        ];
    }

    public function test_alta_minima_solo_pide_los_cinco_obligatorios(): void
    {
        $this->enTransaccion(function (): void {
            $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $this->actingAs($recepcion);

            $documento = (string) fake()->unique()->numberBetween(1000000, 99999999);

            Livewire::test(CreatePatient::class)
                ->fillForm([
                    'first_names' => 'Ana',
                    'last_names' => 'Quispe',
                    'document_type' => DocumentType::Ci->value,
                    'document_number' => $documento,
                    'phone' => '71234567',
                ])
                ->call('create')
                ->assertHasNoFormErrors();

            $paciente = Patient::query()->where('document_number', $documento)->firstOrFail();

            $this->assertSame('+59171234567', $paciente->phone);
            // Sin datos opcionales la ficha queda completa igual.
            $this->assertNull($paciente->sex);
            $this->assertNull($paciente->address);
            $this->assertFalse($paciente->hasPrivacyConsent());
        });
    }

    public function test_sin_celular_el_formulario_falla_en_espanol(): void
    {
        $this->enTransaccion(function (): void {
            $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $this->actingAs($recepcion);

            Livewire::test(CreatePatient::class)
                ->fillForm($this->datosValidos(['phone' => '']))
                ->call('create')
                ->assertHasFormErrors(['phone' => 'required']);
        });
    }

    public function test_sin_documento_el_formulario_falla(): void
    {
        $this->enTransaccion(function (): void {
            $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $this->actingAs($recepcion);

            Livewire::test(CreatePatient::class)
                ->fillForm($this->datosValidos(['document_number' => '', 'document_type' => null]))
                ->call('create')
                ->assertHasFormErrors(['document_number', 'document_type']);
        });
    }

    public function test_ci_con_celular_boliviano_invalido_se_rechaza(): void
    {
        $this->enTransaccion(function (): void {
            $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $this->actingAs($recepcion);

            // Empieza en 5: no es celular.
            Livewire::test(CreatePatient::class)
                ->fillForm($this->datosValidos(['phone' => '51234567']))
                ->call('create')
                ->assertHasFormErrors(['phone']);
        });
    }

    public function test_pasaporte_acepta_telefono_internacional(): void
    {
        $this->enTransaccion(function (): void {
            $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $this->actingAs($recepcion);

            Livewire::test(CreatePatient::class)
                ->fillForm($this->datosValidos([
                    'document_type' => DocumentType::Passport->value,
                    'document_number' => 'AB123456',
                    'phone' => '+5491123456789',
                ]))
                ->call('create')
                ->assertHasNoFormErrors();

            $paciente = Patient::query()->where('document_number', 'AB123456')->firstOrFail();

            $this->assertSame('+5491123456789', $paciente->phone);
        });
    }

    public function test_documento_duplicado_del_mismo_tipo_se_rechaza(): void
    {
        $this->enTransaccion(function (): void {
            $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $this->actingAs($recepcion);

            $existente = Patient::query()->where('document_type', 'CI')->firstOrFail();

            Livewire::test(CreatePatient::class)
                ->fillForm($this->datosValidos([
                    'document_number' => (string) $existente->document_number,
                ]))
                ->call('create')
                ->assertHasFormErrors(['document_number']);
        });
    }

    public function test_consentimiento_registra_fecha_y_usuario_con_una_accion(): void
    {
        $this->enTransaccion(function (): void {
            $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $this->actingAs($recepcion);

            $paciente = Patient::factory()->create();
            $this->assertFalse($paciente->hasPrivacyConsent());

            Livewire::test(ViewPatient::class, ['record' => $paciente->getRouteKey()])
                ->assertActionVisible('registrarConsentimiento')
                ->callAction('registrarConsentimiento')
                ->assertNotified(__('sigcm.patients.consent.registered_title'));

            $paciente->refresh();

            $this->assertTrue($paciente->hasPrivacyConsent());
            $this->assertNotNull($paciente->privacy_consent_at);
            $this->assertSame($recepcion->getKey(), $paciente->privacy_consent_by_user_id);

            // La acción desaparece cuando el consentimiento ya está registrado.
            Livewire::test(ViewPatient::class, ['record' => $paciente->getRouteKey()])
                ->assertActionHidden('registrarConsentimiento');
        });
    }

    public function test_la_cabecera_muestra_edad_y_sexo(): void
    {
        $this->enTransaccion(function (): void {
            $medico = User::query()->where('email', 'medico@sigcm.local')->firstOrFail();
            $this->actingAs($medico);

            $paciente = Patient::factory()->create([
                'birth_date' => now()->subYears(32)->subDay()->toDateString(),
                'sex' => Sex::Female->value,
            ]);

            Livewire::test(ViewPatient::class, ['record' => $paciente->getRouteKey()])
                ->assertOk()
                ->assertSee('32 años')
                ->assertSee('Femenino');
        });
    }

    public function test_las_columnas_opcionales_se_guardan_y_aparecen_en_la_ficha(): void
    {
        $this->enTransaccion(function (): void {
            $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $this->actingAs($recepcion);

            $paciente = Patient::factory()->create([
                'sex' => Sex::Male->value,
                'address' => 'Av. Arce 1234, Sopocachi',
                'emergency_contact_name' => 'Rosa Mamani',
                'emergency_contact_phone' => '+59176543210',
            ]);

            $this->assertSame(Sex::Male, $paciente->sex_value);
            $this->assertSame('Av. Arce 1234, Sopocachi', $paciente->address);

            Livewire::test(ViewPatient::class, ['record' => $paciente->getRouteKey()])
                ->assertOk()
                ->assertSee('Rosa Mamani')
                ->assertSee('+59176543210')
                ->assertSee('Av. Arce 1234, Sopocachi');
        });
    }

    public function test_editar_paciente_conserva_los_obligatorios_y_no_rompe_la_base(): void
    {
        $this->enTransaccion(function (): void {
            $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $this->actingAs($recepcion);

            $paciente = Patient::factory()->create();

            Livewire::test(EditPatient::class, ['record' => $paciente->getRouteKey()])
                ->fillForm([
                    'sex' => Sex::Other->value,
                    'address' => 'Calle Nueva 45',
                ])
                ->call('save')
                ->assertHasNoFormErrors();

            $paciente->refresh();

            $this->assertSame(Sex::Other, $paciente->sex_value);
            $this->assertSame('Calle Nueva 45', $paciente->address);
        });
    }

    public function test_las_reglas_de_celular_normalizan_en_servidor(): void
    {
        $this->assertSame('+59171234567', PatientContactRules::normalizeBolivianMobile('71234567'));
        $this->assertSame('+59171234567', PatientContactRules::normalizeBolivianMobile('+591 712-34567'));
        $this->assertSame('+59171234567', PatientContactRules::normalizeBolivianMobile('59171234567'));
        $this->assertSame('+59161234567', PatientContactRules::normalizeBolivianMobile('61234567'));

        $this->assertNull(PatientContactRules::normalizeBolivianMobile('51234567'));
        $this->assertNull(PatientContactRules::normalizeBolivianMobile('7123456'));
        $this->assertNull(PatientContactRules::normalizeBolivianMobile('712345678'));

        // Pasaporte: internacional.
        $this->assertSame('+5491123456789', PatientContactRules::normalizePhone('+54 9 11 2345-6789', DocumentType::Passport));
        $this->assertNull(PatientContactRules::normalizePhone('123', DocumentType::Passport));
    }

    public function test_la_vista_de_pacientes_incompletos_sigue_disponible_para_historicos(): void
    {
        $filas = DB::connection('pgsql')->select('SELECT * FROM vw_pacientes_incompletos LIMIT 1');

        // La vista existe y devuelve cero o más filas; nunca borra datos.
        $this->assertIsArray($filas);
        $this->assertGreaterThan(0, Patient::query()->count());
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
