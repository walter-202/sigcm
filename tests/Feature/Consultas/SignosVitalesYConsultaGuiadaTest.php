<?php

declare(strict_types=1);

namespace Tests\Feature\Consultas;

use App\Actions\Clinical\FirmarConsulta;
use App\Enums\AppointmentStatus;
use App\Enums\ConsultationStatus;
use App\Filament\Resources\MedicalConsultations\Pages\CreateMedicalConsultation;
use App\Filament\Resources\MedicalConsultations\Pages\EditMedicalConsultation;
use App\Filament\Resources\MedicalConsultations\Pages\ViewMedicalConsultation;
use App\Filament\Resources\Patients\Pages\ViewPatient;
use App\Models\Appointment;
use App\Models\ClinicalObservation;
use App\Models\Doctor;
use App\Models\MedicalConsultation;
use App\Models\ObservationCode;
use App\Models\Patient;
use App\Models\PatientAllergy;
use App\Models\PatientCondition;
use App\Models\PatientMedication;
use App\Models\Site;
use App\Models\User;
use App\Support\Security\SignatureReauthGuard;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class SignosVitalesYConsultaGuiadaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        Filament::setCurrentPanel('admin');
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

    /**
     * @return array{User, Doctor, Patient, Site}
     */
    private function contextoMedico(): array
    {
        /** @var User $medico */
        $medico = User::query()->where('email', 'medico@sigcm.local')->firstOrFail();
        $doctor = $medico->doctor ?? Doctor::query()->orderBy('id')->firstOrFail();

        if ((int) $doctor->user_id !== (int) $medico->id) {
            $doctor->update(['user_id' => $medico->id]);
            $doctor->refresh();
        }

        $site = $doctor->sites()->orderBy('sites.id')->first() ?? Site::query()->orderBy('id')->firstOrFail();
        $patient = Patient::query()->orderBy('id')->firstOrFail();

        return [$medico, $doctor, $patient, $site];
    }

    public function test_catalogo_observation_codes_existe_y_bloquea_fuera_de_rango_plausible(): void
    {
        $this->enTransaccion(function (): void {
            [$medico, $doctor, $patient] = $this->contextoMedico();

            $this->assertSame(
                10,
                ObservationCode::query()->whereIn('code', [
                    'blood_pressure',
                    'systolic_bp',
                    'diastolic_bp',
                    'heart_rate',
                    'respiratory_rate',
                    'temperature',
                    'spo2',
                    'weight',
                    'height',
                    'bmi',
                ])->count(),
            );

            $this->actingAs($medico);

            // Fuera de rango plausible en el formulario (SpO2 = 500 %)
            Livewire::test(CreateMedicalConsultation::class)
                ->fillForm([
                    'patient_id' => $patient->id,
                    'doctor_id' => $doctor->id,
                    'occurred_at' => now()->subMinutes(5)->format('Y-m-d H:i:s'),
                    'chief_complaint' => 'Control respiratorio',
                    'observations' => [
                        'vital-1' => [
                            'code' => 'spo2',
                            'unit_code' => '%',
                            'value_number' => 500,
                            'observed_at' => now()->subMinutes(4)->format('Y-m-d H:i:s'),
                        ],
                    ],
                ])
                ->call('create')
                ->assertHasFormErrors(['observations.vital-1.value_number']);

            // Misma barrera en PostgreSQL (trigger fn_validar_observacion_clinica)
            $consultation = MedicalConsultation::factory()->create([
                'patient_id' => $patient->id,
                'doctor_id' => $doctor->id,
                'status' => ConsultationStatus::Draft,
            ]);

            $this->expectException(QueryException::class);

            ClinicalObservation::query()->create([
                'consultation_id' => $consultation->id,
                'code' => 'spo2',
                'value_number' => 500,
                'value_text' => null,
                'unit_code' => '%',
                'observed_at' => now(),
                'created_at' => now(),
            ]);
        });
    }

    public function test_presion_arterial_dual_exige_sistolica_mayor_que_diastolica_y_fija_unidad(): void
    {
        $this->enTransaccion(function (): void {
            [$medico, $doctor, $patient] = $this->contextoMedico();
            $this->actingAs($medico);

            Livewire::test(CreateMedicalConsultation::class)
                ->fillForm([
                    'patient_id' => $patient->id,
                    'doctor_id' => $doctor->id,
                    'occurred_at' => now()->subMinutes(5)->format('Y-m-d H:i:s'),
                    'chief_complaint' => 'Control de presión arterial',
                    'observations' => [
                        'vital-bp' => [
                            'code' => 'blood_pressure',
                            'unit_code' => 'mmHg',
                            'systolic' => 80,
                            'diastolic' => 120,
                            'observed_at' => now()->subMinutes(4)->format('Y-m-d H:i:s'),
                        ],
                    ],
                ])
                ->call('create')
                ->assertHasFormErrors(['observations.vital-bp.systolic']);

            // Intento directo en PostgreSQL con sistólica = diastólica debe fallar
            $draft = MedicalConsultation::factory()->create([
                'patient_id' => $patient->id,
                'doctor_id' => $doctor->id,
                'status' => ConsultationStatus::Draft,
            ]);

            $blockedInPg = false;
            DB::connection('pgsql')->transaction(function () use ($draft, &$blockedInPg): void {
                DB::connection('pgsql')->statement('SAVEPOINT test_bp_pg');

                try {
                    ClinicalObservation::query()->create([
                        'consultation_id' => $draft->id,
                        'code' => 'blood_pressure',
                        'value_number' => null,
                        'value_text' => '110/110',
                        'unit_code' => 'mmHg',
                        'observed_at' => now(),
                        'created_at' => now(),
                    ]);
                } catch (QueryException) {
                    DB::connection('pgsql')->statement('ROLLBACK TO SAVEPOINT test_bp_pg');
                    $blockedInPg = true;
                }
            });
            $this->assertTrue($blockedInPg);

            // PA válida con intento de alterar `unit_code`: guarda `132/84` y fuerza `mmHg`
            Livewire::test(CreateMedicalConsultation::class)
                ->fillForm([
                    'patient_id' => $patient->id,
                    'doctor_id' => $doctor->id,
                    'occurred_at' => now()->subMinutes(5)->format('Y-m-d H:i:s'),
                    'chief_complaint' => 'Control tensional válido',
                    'observations' => [
                        'vital-bp' => [
                            'code' => 'blood_pressure',
                            'unit_code' => 'PSI',
                            'systolic' => 132,
                            'diastolic' => 84,
                            'observed_at' => now()->subMinutes(4)->format('Y-m-d H:i:s'),
                        ],
                    ],
                ])
                ->call('create')
                ->assertHasNoFormErrors();

            $created = MedicalConsultation::query()
                ->where('chief_complaint', 'Control tensional válido')
                ->firstOrFail();

            $bp = $created->observations()->where('code', 'blood_pressure')->firstOrFail();
            $this->assertSame('132/84', $bp->value_text);
            $this->assertSame('mmHg', $bp->unit_code);
        });
    }

    public function test_imc_automatico_y_alertas_en_consulta_ficha_e_impresion(): void
    {
        $this->enTransaccion(function (): void {
            [$medico, $doctor] = $this->contextoMedico();
            $patient = Patient::factory()->create();
            $this->actingAs($medico);

            Livewire::test(CreateMedicalConsultation::class)
                ->fillForm([
                    'patient_id' => $patient->id,
                    'doctor_id' => $doctor->id,
                    'occurred_at' => now()->subMinutes(5)->format('Y-m-d H:i:s'),
                    'chief_complaint' => 'Control antropométrico y febril',
                    'observations' => [
                        'vital-w' => [
                            'code' => 'weight',
                            'unit_code' => 'kg',
                            'value_number' => 82,
                            'observed_at' => now()->subMinutes(4)->format('Y-m-d H:i:s'),
                        ],
                        'vital-h' => [
                            'code' => 'height',
                            'unit_code' => 'cm',
                            'value_number' => 172,
                            'observed_at' => now()->subMinutes(4)->format('Y-m-d H:i:s'),
                        ],
                        'vital-t' => [
                            'code' => 'temperature',
                            'unit_code' => '°C',
                            'value_number' => 38.6,
                            'observed_at' => now()->subMinutes(4)->format('Y-m-d H:i:s'),
                        ],
                    ],
                ])
                ->assertSee('27.7')
                ->assertSee(__('sigcm.consultation.vitals.alerts.out_of_normal_heading'))
                ->call('create')
                ->assertHasNoFormErrors();

            $consultation = MedicalConsultation::query()
                ->where('chief_complaint', 'Control antropométrico y febril')
                ->firstOrFail();

            $bmi = $consultation->observations()->where('code', 'bmi')->first();
            $this->assertNotNull($bmi);
            $this->assertEqualsWithDelta(27.7, (float) $bmi->value_number, 0.01);
            $this->assertSame('kg/m²', $bmi->unit_code);

            Livewire::test(ViewMedicalConsultation::class, ['record' => $consultation->getRouteKey()])
                ->assertOk()
                ->assertSee(__('sigcm.consultation.vitals.alerts.out_of_normal_heading'))
                ->assertSee('27.7 kg/m²')
                ->assertSee('38.6 °C')
                ->assertSee(__('sigcm.consultation.vitals.status.high'));

            Livewire::test(ViewPatient::class, ['record' => $patient->getRouteKey()])
                ->assertOk()
                ->assertSee('38.6 °C')
                ->assertSee(__('sigcm.consultation.vitals.status.high'));

            $this->get(route('sigcm.print.consultation', $consultation))
                ->assertOk()
                ->assertSee('Índice de masa corporal (IMC)')
                ->assertSee('27.7')
                ->assertSee('Temperatura corporal')
                ->assertSee('38.6')
                ->assertSee(__('sigcm.consultation.vitals.status.high'));

            // Al editar peso en EditMedicalConsultation se recalcula el IMC
            $weightObs = $consultation->observations()->where('code', 'weight')->firstOrFail();

            Livewire::test(EditMedicalConsultation::class, ['record' => $consultation->getRouteKey()])
                ->assertOk()
                ->assertSee(__('sigcm.consultation.wizard.steps.context'))
                ->assertSee(__('sigcm.consultation.wizard.steps.diagnosis_plan'))
                ->set("data.observations.record-{$weightObs->id}.value_number", 70)
                ->call('save')
                ->assertHasNoFormErrors();

            $bmiUpdated = $consultation->observations()->where('code', 'bmi')->first();
            $this->assertNotNull($bmiUpdated);
            $this->assertEqualsWithDelta(23.7, (float) $bmiUpdated->value_number, 0.05);
        });
    }

    public function test_wizard_cita_autocompletada_panel_de_antecedentes_slide_over_y_firma(): void
    {
        $this->enTransaccion(function (): void {
            [$medico, $doctor, , $site] = $this->contextoMedico();
            $patient = Patient::factory()->create();

            PatientAllergy::factory()->create([
                'patient_id' => $patient->id,
                'substance' => 'IbuprofenoSeveroTest',
                'severity' => 'severe',
                'clinical_status' => 'active',
            ]);
            PatientCondition::factory()->create([
                'patient_id' => $patient->id,
                'code' => 'E11',
                'display' => 'Diabetes mellitus tipo 2',
                'clinical_status' => 'active',
            ]);
            PatientMedication::factory()->create([
                'patient_id' => $patient->id,
                'medication_name' => 'Metformina 850 mg',
                'dose' => '1 comp',
                'frequency' => 'Cada 12 h',
                'status' => 'active',
            ]);

            $previousSigned = MedicalConsultation::factory()->create([
                'patient_id' => $patient->id,
                'doctor_id' => $doctor->id,
                'status' => ConsultationStatus::Draft,
                'occurred_at' => now()->subDays(10),
                'chief_complaint' => 'Control previo de glucemia',
                'subjective' => 'Detalle de anamnesis previa en slide-over.',
            ]);
            $previousSigned->diagnoses()->create([
                'code_system' => 'CIE-10',
                'code' => 'E11',
                'diagnosis_text' => 'Diabetes mellitus compensada',
                'certainty' => 'confirmed',
                'is_primary' => true,
                'created_at' => now()->subDays(10),
            ]);
            ClinicalObservation::query()->create([
                'consultation_id' => $previousSigned->id,
                'code' => 'spo2',
                'value_number' => 98,
                'value_text' => null,
                'unit_code' => '%',
                'observed_at' => now()->subDays(10),
                'created_at' => now()->subDays(10),
            ]);
            app(FirmarConsulta::class)->handle($previousSigned, $medico->id, 'Control diabetes #23');

            $appointment = Appointment::factory()->create([
                'patient_id' => $patient->id,
                'doctor_id' => $doctor->id,
                'site_id' => $site->id,
                'starts_at' => now()->subMinutes(15),
                'ends_at' => now()->addMinutes(15),
                'status' => AppointmentStatus::CheckedIn,
                'reason' => 'Dolor lumbar agudo desde cita',
            ]);

            $this->actingAs($medico);

            $createPage = Livewire::test(CreateMedicalConsultation::class)
                ->assertOk()
                ->assertSee(__('sigcm.consultation.wizard.steps.context'))
                ->assertSee(__('sigcm.consultation.wizard.steps.anamnesis'))
                ->assertSee(__('sigcm.consultation.wizard.steps.exam_vitals'))
                ->assertSee(__('sigcm.consultation.wizard.steps.diagnosis_plan'));

            // Verificar que hasUnsavedChangesAlerts está habilitado en Create y Edit
            $this->assertTrue(property_exists($createPage->instance(), 'savedDataHash'));

            // Al seleccionar cita se completan paciente, médico, fecha local y motivo
            $createPage
                ->set('data.appointment_id', $appointment->id)
                ->assertSet('data.patient_id', $patient->id)
                ->assertSet('data.doctor_id', $doctor->id)
                ->assertSet('data.chief_complaint', 'Dolor lumbar agudo desde cita')
                ->assertSee(__('sigcm.consultation.context_panel.severe_allergy_heading'))
                ->assertSee('IbuprofenoSeveroTest')
                ->assertSee('Diabetes mellitus tipo 2')
                ->assertSee('Metformina 850 mg')
                ->assertSee('98 %')
                ->assertSee('Control previo de glucemia');

            // El slide-over de la consulta previa se abre y muestra el detalle sin salir
            $slideAction = TestAction::make('verConsultaPrevia0')->schemaComponent('recent_consultation_0');
            $createPage
                ->mountAction($slideAction)
                ->assertActionMounted($slideAction);

            $modalSchemaName = $createPage->instance()->getMountedActionSchemaName();
            $modalHtml = $modalSchemaName !== null
                ? ($createPage->instance()->getSchema($modalSchemaName)?->toHtml() ?? '')
                : '';
            $this->assertStringContainsString('Detalle de anamnesis previa en slide-over.', $modalHtml);

            $createPage->unmountAction();

            // Firma inmediata desde el Wizard calcula e incluye IMC
            SignatureReauthGuard::markConfirmed();

            $createPage
                ->fillForm([
                    'appointment_id' => $appointment->id,
                    'patient_id' => $patient->id,
                    'doctor_id' => $doctor->id,
                    'occurred_at' => now()->subMinutes(5)->format('Y-m-d H:i:s'),
                    'chief_complaint' => 'Dolor lumbar agudo desde cita',
                    'subjective' => 'Lumbalgia mecánica de 48h.',
                    'objective' => 'Lasègue negativo.',
                    'assessment' => 'Lumbalgia aguda.',
                    'plan' => 'Fisioterapia y analgésico seguro (sin AINEs por alergia).',
                    'observations' => [
                        'w' => [
                            'code' => 'weight',
                            'unit_code' => 'kg',
                            'value_number' => 70,
                            'observed_at' => now()->subMinutes(4)->format('Y-m-d H:i:s'),
                        ],
                        'h' => [
                            'code' => 'height',
                            'unit_code' => 'cm',
                            'value_number' => 175,
                            'observed_at' => now()->subMinutes(4)->format('Y-m-d H:i:s'),
                        ],
                    ],
                    'diagnoses' => [
                        'dx-1' => [
                            'code_system' => 'CIE-10',
                            'code' => 'M54.5',
                            'diagnosis_text' => 'Lumbago no especificado',
                            'certainty' => 'confirmed',
                            'is_primary' => true,
                        ],
                    ],
                ])
                ->callAction('registrarYFirmarAhora', data: [
                    'episode_title' => 'Episodio lumbalgia #23',
                ])
                ->assertNotified(__('sigcm.ui.notifications.consultation_signed'));

            $signed = MedicalConsultation::query()
                ->where('appointment_id', $appointment->id)
                ->firstOrFail();

            $this->assertSame(ConsultationStatus::Signed, $signed->status);
            $bmi = $signed->observations()->where('code', 'bmi')->first();
            $this->assertNotNull($bmi);
            $this->assertEqualsWithDelta(22.9, (float) $bmi->value_number, 0.05);
        });
    }
}
