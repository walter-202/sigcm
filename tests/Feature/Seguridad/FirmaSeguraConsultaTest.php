<?php

declare(strict_types=1);

namespace Tests\Feature\Seguridad;

use App\Actions\Clinical\FirmarConsulta;
use App\Enums\ConsultationStatus;
use App\Filament\Resources\MedicalConsultations\Pages\ViewMedicalConsultation;
use App\Models\AuditEvent;
use App\Models\ClinicalOrder;
use App\Models\ConsultationDiagnosis;
use App\Models\Doctor;
use App\Models\MedicalConsultation;
use App\Models\Patient;
use App\Models\Prescription;
use App\Models\PrescriptionItem;
use App\Models\User;
use App\Policies\MedicalConsultationPolicy;
use App\Settings\SecuritySettings;
use App\Support\Audit\AuditSummary;
use App\Support\Security\SignatureReauthGuard;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class FirmaSeguraConsultaTest extends TestCase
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
            SignatureReauthGuard::forget();
            $connection->rollBack();
            app(SecuritySettings::class)->refresh();
        }
    }

    private function usuario(string $email): User
    {
        return User::query()->where('email', $email)->firstOrFail();
    }

    private function borradorConDiagnostico(Patient $patient, Doctor $doctor, string $complaint = 'Control clínico'): MedicalConsultation
    {
        $consultation = MedicalConsultation::factory()->create([
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'status' => ConsultationStatus::Draft,
            'chief_complaint' => $complaint,
        ]);

        ConsultationDiagnosis::query()->create([
            'consultation_id' => $consultation->id,
            'code_system' => 'CIE-10',
            'code' => 'I10',
            'diagnosis_text' => 'Hipertensión arterial esencial',
            'certainty' => 'confirmed',
            'is_primary' => true,
            'created_at' => now(),
        ]);

        return $consultation;
    }

    public function test_modal_de_firma_muestra_resumen_y_aviso_de_inmutabilidad(): void
    {
        $this->enTransaccion(function (): void {
            $medico = $this->usuario('medico@sigcm.local');
            $doctor = $medico->doctor ?? Doctor::query()->orderBy('id')->firstOrFail();
            $doctor->update(['user_id' => $medico->id]);
            $patient = Patient::query()->orderBy('id')->firstOrFail();

            $consultation = $this->borradorConDiagnostico($patient, $doctor, 'Cefalea opresiva de 48 horas');

            $prescription = Prescription::query()->create([
                'consultation_id' => $consultation->id,
                'issued_at' => null,
                'status' => 'draft',
                'notes' => 'Tratamiento sintomático',
            ]);

            PrescriptionItem::query()->create([
                'prescription_id' => $prescription->id,
                'medication_name' => 'Paracetamol 500 mg',
                'dose' => '1 comprimido',
                'route' => 'Oral',
                'frequency' => 'Cada 8 horas',
                'duration_days' => 5,
                'created_at' => now(),
            ]);

            $prescription->update([
                'status' => 'issued',
                'issued_at' => now(),
            ]);

            ClinicalOrder::query()->create([
                'consultation_id' => $consultation->id,
                'order_type' => 'lab',
                'title' => 'Hemograma completo',
                'status' => 'ordered',
                'priority' => 'routine',
                'ordered_at' => now(),
                'created_at' => now(),
            ]);

            $this->actingAs($medico->refresh());

            $page = Livewire::test(ViewMedicalConsultation::class, ['record' => $consultation->getRouteKey()])
                ->mountAction('firmarConsulta')
                ->assertActionMounted('firmarConsulta');

            $schemaName = $page->instance()->getMountedActionSchemaName();
            $schemaHtml = $schemaName !== null ? (string) $page->instance()->getSchema($schemaName)?->toHtml() : '';
            $modalDescription = (string) ($page->instance()->getMountedAction()?->getModalDescription() ?? '');

            $this->assertStringContainsString($patient->full_name, $schemaHtml);
            $this->assertStringContainsString('CIE-10 I10: Hipertensión arterial esencial', $schemaHtml);
            $this->assertStringContainsString('Paracetamol 500 mg', $schemaHtml);
            $this->assertStringContainsString('Hemograma completo', $schemaHtml);
            $this->assertStringContainsString('Una vez firmada no se puede modificar; solo se puede enmendar.', $schemaHtml);
            $this->assertSame('Una vez firmada no se puede modificar; solo se puede enmendar.', $modalDescription);
        });
    }

    public function test_no_permite_firmar_sin_diagnostico_principal_ni_motivo(): void
    {
        $this->enTransaccion(function (): void {
            $medico = $this->usuario('medico@sigcm.local');
            $doctor = $medico->doctor ?? Doctor::query()->orderBy('id')->firstOrFail();
            $doctor->update(['user_id' => $medico->id]);
            $patient = Patient::query()->orderBy('id')->firstOrFail();

            $sinDiagnostico = MedicalConsultation::factory()->create([
                'patient_id' => $patient->id,
                'doctor_id' => $doctor->id,
                'status' => ConsultationStatus::Draft,
                'chief_complaint' => 'Dolor abdominal leve',
            ]);

            $sinMotivo = MedicalConsultation::factory()->create([
                'patient_id' => $patient->id,
                'doctor_id' => $doctor->id,
                'status' => ConsultationStatus::Draft,
                'chief_complaint' => '',
            ]);

            ConsultationDiagnosis::query()->create([
                'consultation_id' => $sinMotivo->id,
                'code_system' => 'CIE-10',
                'code' => 'R10',
                'diagnosis_text' => 'Dolor abdominal inespecífico',
                'certainty' => 'confirmed',
                'is_primary' => true,
                'created_at' => now(),
            ]);

            $rechazoDiagnostico = false;

            try {
                app(FirmarConsulta::class)->handle($sinDiagnostico, (int) $medico->id);
            } catch (InvalidArgumentException $exception) {
                $rechazoDiagnostico = str_contains($exception->getMessage(), __('sigcm.consultation.errors.primary_diagnosis_required'));
            }

            $this->assertTrue($rechazoDiagnostico);
            $this->assertSame(ConsultationStatus::Draft, $sinDiagnostico->fresh()?->status);

            $rechazoMotivo = false;

            try {
                app(FirmarConsulta::class)->handle($sinMotivo, (int) $medico->id);
            } catch (InvalidArgumentException) {
                $rechazoMotivo = true;
            }

            $this->assertTrue($rechazoMotivo);
            $this->assertSame(ConsultationStatus::Draft, $sinMotivo->fresh()?->status);

            $this->actingAs($medico->refresh());
            SignatureReauthGuard::markConfirmed();

            Livewire::test(ViewMedicalConsultation::class, ['record' => $sinDiagnostico->getRouteKey()])
                ->callAction('firmarConsulta', data: [
                    'episode_title' => 'Intento sin diagnóstico',
                ])
                ->assertNotified('No se pudo firmar la consulta');

            $this->assertSame(ConsultationStatus::Draft, $sinDiagnostico->fresh()?->status);
        });
    }

    public function test_contrasena_incorrecta_no_firma_y_ventana_de_gracia_evita_repedirla(): void
    {
        $this->enTransaccion(function (): void {
            $medico = $this->usuario('medico@sigcm.local');
            $medico->update(['password' => Hash::make('ClaveFirma2026!')]);
            $doctor = $medico->doctor ?? Doctor::query()->orderBy('id')->firstOrFail();
            $doctor->update(['user_id' => $medico->id]);
            $patient = Patient::query()->orderBy('id')->firstOrFail();

            $primera = $this->borradorConDiagnostico($patient, $doctor, 'Primera consulta con clave');
            $segunda = $this->borradorConDiagnostico($patient, $doctor, 'Segunda consulta en ventana de gracia');
            $tercera = $this->borradorConDiagnostico($patient, $doctor, 'Tercera consulta sin clave obligatoria');

            $this->actingAs($medico->refresh());
            SignatureReauthGuard::forget();

            Livewire::test(ViewMedicalConsultation::class, ['record' => $primera->getRouteKey()])
                ->callAction('firmarConsulta', data: [
                    'episode_title' => 'Intento fallido',
                    'current_password' => 'ContrasenaIncorrecta!',
                ])
                ->assertHasActionErrors(['current_password']);

            $this->assertSame(ConsultationStatus::Draft, $primera->fresh()?->status);

            Livewire::test(ViewMedicalConsultation::class, ['record' => $primera->getRouteKey()])
                ->callAction('firmarConsulta', data: [
                    'episode_title' => 'Firma con clave correcta',
                    'current_password' => 'ClaveFirma2026!',
                ])
                ->assertHasNoActionErrors()
                ->assertNotified('Consulta firmada y expediente actualizado');

            $this->assertSame(ConsultationStatus::Signed, $primera->fresh()?->status);
            $this->assertFalse(SignatureReauthGuard::requiresPassword());

            Livewire::test(ViewMedicalConsultation::class, ['record' => $segunda->getRouteKey()])
                ->callAction('firmarConsulta', data: [
                    'episode_title' => 'Firma dentro de ventana de gracia',
                ])
                ->assertHasNoActionErrors()
                ->assertNotified('Consulta firmada y expediente actualizado');

            $this->assertSame(ConsultationStatus::Signed, $segunda->fresh()?->status);

            SignatureReauthGuard::forget();
            $this->assertTrue(SignatureReauthGuard::requiresPassword());

            $settings = app(SecuritySettings::class);
            $settings->require_password_on_sign = false;
            $settings->save();
            $settings->refresh();

            $this->assertFalse(SignatureReauthGuard::requiresPassword());

            Livewire::test(ViewMedicalConsultation::class, ['record' => $tercera->getRouteKey()])
                ->callAction('firmarConsulta', data: [
                    'episode_title' => 'Firma con reautenticación desactivada',
                ])
                ->assertHasNoActionErrors()
                ->assertNotified('Consulta firmada y expediente actualizado');

            $this->assertSame(ConsultationStatus::Signed, $tercera->fresh()?->status);
        });
    }

    public function test_medico_sin_permiso_no_firma_consulta_ajena_y_super_admin_con_permiso_deja_rastro_registrado_por(): void
    {
        $this->enTransaccion(function (): void {
            $medico = $this->usuario('medico@sigcm.local');
            $ownDoctor = $medico->doctor ?? Doctor::query()->orderBy('id')->firstOrFail();
            $ownDoctor->update(['user_id' => $medico->id]);
            $otherDoctor = Doctor::query()->whereKeyNot($ownDoctor->id)->firstOrFail();
            $patient = Patient::query()->orderBy('id')->firstOrFail();

            $ajena = $this->borradorConDiagnostico($patient, $otherDoctor, 'Consulta de otro especialista');

            $this->assertFalse(MedicalConsultationPolicy::allowsSign($medico, $ajena));

            $admin = $this->usuario('admin@sigcm.local');
            Permission::firstOrCreate([
                'name' => MedicalConsultationPolicy::REGISTER_ON_BEHALF_PERMISSION,
                'guard_name' => 'web',
            ]);
            $admin->givePermissionTo(MedicalConsultationPolicy::REGISTER_ON_BEHALF_PERMISSION);
            $admin->refresh();

            $this->assertTrue(MedicalConsultationPolicy::allowsSign($admin, $ajena));

            $this->actingAs($admin);
            SignatureReauthGuard::markConfirmed();

            $expectedLabel = __('sigcm.consultation.registered_on_behalf', [
                'actor' => $admin->name,
                'doctor' => $otherDoctor->full_name,
            ]);

            $page = Livewire::test(ViewMedicalConsultation::class, ['record' => $ajena->getRouteKey()])
                ->mountAction('firmarConsulta')
                ->assertActionMounted('firmarConsulta');

            $schemaName = $page->instance()->getMountedActionSchemaName();
            $schemaHtml = $schemaName !== null ? (string) $page->instance()->getSchema($schemaName)?->toHtml() : '';
            $this->assertStringContainsString($expectedLabel, $schemaHtml);

            $page->setActionData([
                'episode_title' => 'Firma delegada con trazabilidad',
            ])
                ->callMountedAction()
                ->assertHasNoActionErrors()
                ->assertNotified('Consulta firmada y expediente actualizado');

            $signed = $ajena->fresh(['registeredBy', 'doctor']);
            $this->assertNotNull($signed);
            $this->assertSame(ConsultationStatus::Signed, $signed->status);
            $this->assertSame($admin->id, $signed->registered_by_user_id);
            $this->assertTrue($signed->isRegisteredOnBehalf());
            $this->assertSame($expectedLabel, $signed->registeredOnBehalfLabel());

            Livewire::test(ViewMedicalConsultation::class, ['record' => $signed->getRouteKey()])
                ->assertSee($expectedLabel);

            $this->get(route('sigcm.print.consultation', $signed))
                ->assertOk()
                ->assertSee($expectedLabel);

            $signAudit = AuditEvent::query()
                ->where('entity_name', 'medical_consultations')
                ->where('entity_id', $signed->id)
                ->where('operation', 'SIGN')
                ->latest('id')
                ->first();

            $this->assertNotNull($signAudit);
            $this->assertSame($admin->id, $signAudit->actor_user_id);
            $this->assertSame($admin->name, $signAudit->changed_fields['registered_by_name'] ?? null);
            $this->assertSame($otherDoctor->full_name, $signAudit->changed_fields['on_behalf_of_doctor'] ?? null);
            $this->assertStringContainsString($expectedLabel, AuditSummary::inline($signAudit->changed_fields));
        });
    }
}
