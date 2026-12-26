<?php

declare(strict_types=1);

namespace Tests\Feature\Clinical;

use App\Actions\Clinical\RegistrarConsentimiento;
use App\Actions\Clinical\RegistrarResultadoOrden;
use App\Actions\Clinical\RevocarConsentimiento;
use App\Models\AuditEvent;
use App\Models\ClinicalDocument;
use App\Models\ClinicalOrder;
use App\Models\ConsentTemplate;
use App\Models\MedicalConsultation;
use App\Models\Patient;
use App\Models\PatientConsent;
use App\Models\User;
use App\Policies\PatientConsentPolicy;
use App\Settings\PatientSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\TestCase;

final class ConsentimientoClinicoTest extends TestCase
{
    private User $doctor;

    private Patient $patient;

    private MedicalConsultation $visit;

    private ClinicalOrder $order;

    private ConsentTemplate $template;

    private function scenario(callable $test): void
    {
        config(['database.default' => 'pgsql']);
        $db = DB::connection('pgsql');
        $db->beginTransaction();
        try {
            $this->doctor = User::query()->where('email', 'medico@sigcm.local')->firstOrFail();
            $this->actingAs($this->doctor);
            $this->patient = Patient::factory()->create(['birth_date' => today()->subYears(30)]);
            $this->visit = MedicalConsultation::factory()->create([
                'patient_id' => $this->patient->id, 'doctor_id' => $this->doctor->doctor->id,
            ]);
            $this->order = ClinicalOrder::factory()->create([
                'consultation_id' => $this->visit->id, 'order_type' => 'procedure', 'ordered_at' => now()->subMinutes(5),
            ]);
            $this->template = $this->template('procedimiento');
            $test();
        } finally {
            $db->rollBack();
        }
    }

    private function template(string $type): ConsentTemplate
    {
        return ConsentTemplate::query()->create([
            'code' => 'QA-'.$type, 'title' => 'Constancia sintética', 'consent_type' => $type,
            'version' => 2, 'body' => 'Prueba sin valor clínico.', 'is_active' => true,
        ]);
    }

    /** @param array<string, mixed> $values */
    private function register(array $values = []): PatientConsent
    {
        return app(RegistrarConsentimiento::class)->handle($this->doctor, $this->patient, $values + [
            'consent_template_id' => $this->template->id, 'clinical_order_id' => $this->order->id,
            'signer' => 'paciente', 'paper_signed' => true, 'signed_at' => now(),
        ], $this->visit);
    }

    private function requireConsent(): void
    {
        app(PatientSettings::class)->fill(['consent_required_order_types' => ['procedure']])->save();
    }

    public function test_edad_en_la_firma_y_fecha_desconocida_exigen_representante_completo(): void
    {
        $this->scenario(function (): void {
            foreach ([today()->subYears(12), null] as $birth) {
                $this->patient->update(['birth_date' => $birth]);
                expect(fn () => $this->register())->toThrow(ValidationException::class, __('consents.errors.representative'));
                expect(fn () => $this->register(['signer' => 'representante']))->toThrow(ValidationException::class);
            }

            $consent = $this->register([
                'signer' => 'representante', 'representative_name' => 'Prueba', 'representative_document' => 'QA-123',
                'relationship' => 'Tutor', 'template_version' => 99, 'consent_type' => 'rechazo', 'recorded_by' => 0,
            ]);
            $this->assertSame(2, $consent->template_version);
            $this->assertSame('procedimiento', $consent->consent_type);
            $this->assertSame($this->doctor->id, $consent->recorded_by);
            $this->assertArrayNotHasKey('representative_document', $consent->toArray());
        });
    }

    public function test_recepcion_y_medico_de_otra_consulta_no_registran_ni_revocan(): void
    {
        $this->scenario(function (): void {
            $consent = $this->register();
            $desk = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $policy = app(PatientConsentPolicy::class);
            $this->assertFalse($policy->viewAny($desk));
            $this->assertFalse($policy->view($desk, $consent));
            expect(fn () => app(RegistrarConsentimiento::class)->handle($desk, $this->patient, []))->toThrow(AuthorizationException::class);
            expect(fn () => app(RevocarConsentimiento::class)->handle($desk, $consent, 'Prueba'))->toThrow(AuthorizationException::class);
            $other = MedicalConsultation::factory()->create(['patient_id' => $this->patient->id]);
            $this->assertFalse($policy->record($this->doctor, $this->patient, $other));
            expect(fn () => app(RegistrarConsentimiento::class)->handle($this->doctor, $this->patient, [], $other))
                ->toThrow(AuthorizationException::class);
        });
    }

    public function test_firma_papel_plantilla_fecha_y_orden_validas_son_obligatorias_si_se_vinculan(): void
    {
        $this->scenario(function (): void {
            $another = ClinicalOrder::factory()->create();
            foreach ([
                ['paper_signed' => false], ['signed_at' => now()->addDay()], ['signed_at' => now()->subHour()],
                ['clinical_order_id' => $another->id],
            ] as $invalid) {
                expect(fn () => $this->register($invalid))->toThrow(ValidationException::class);
            }
            $this->template->update(['is_active' => false]);
            expect(fn () => $this->register())->toThrow(ValidationException::class);
            $this->assertSame(0, $this->patient->consents()->count());
        });
    }

    public function test_escaneo_opcional_debe_existir_y_corresponder_al_paciente_tipo_y_consulta(): void
    {
        $this->scenario(function (): void {
            Storage::fake('local');
            $file = 'clinical-documents/qa.pdf';
            $document = ClinicalDocument::factory()->create([
                'patient_id' => $this->patient->id, 'consultation_id' => $this->visit->id,
                'document_type' => 'consentimiento_informado', 'storage_path' => $file,
            ]);
            expect(fn () => $this->register(['clinical_document_id' => $document->id]))->toThrow(ValidationException::class);
            Storage::disk('local')->put($file, 'QA');
            $foreign = ClinicalDocument::factory()->create(['storage_path' => $file, 'document_type' => 'consentimiento_informado']);
            expect(fn () => $this->register(['clinical_document_id' => $foreign->id]))->toThrow(ValidationException::class);
            $this->assertSame($document->id, $this->register(['clinical_document_id' => $document->id])->clinical_document_id);
        });
    }

    public function test_el_consentimiento_no_acepta_un_adjunto_privado_alterado(): void
    {
        $this->scenario(function (): void {
            Storage::fake('s3');
            $document = ClinicalDocument::factory()->create([
                'patient_id' => $this->patient->id, 'consultation_id' => $this->visit->id,
                'document_type' => 'consentimiento_informado', 'storage_path' => 'clinical-documents/qa.pdf',
                'storage_disk' => 's3', 'size_bytes' => 2, 'sha256' => hash('sha256', 'QA'),
            ]);
            Storage::disk('s3')->put($document->storage_path, 'QB');
            expect(fn () => $this->register(['clinical_document_id' => $document->id]))->toThrow(ValidationException::class);
            $this->assertSame(0, $this->patient->consents()->count());
            Storage::disk('s3')->put($document->storage_path, 'QA');
            $this->assertSame($document->id, $this->register(['clinical_document_id' => $document->id])->clinical_document_id);
        });
    }

    public function test_exigir_consentimiento_bloquea_informe_y_escritura_directa_hasta_autorizar_la_orden_exacta(): void
    {
        $this->scenario(function (): void {
            $this->assertFalse($this->order->requiresConsent());
            $this->requireConsent();
            $this->assertTrue($this->order->requiresConsent());
            $this->register(['clinical_order_id' => null]);
            $other = ClinicalOrder::factory()->create(['consultation_id' => $this->visit->id]);
            $this->register(['clinical_order_id' => $other->id]);
            $this->register(['consent_template_id' => $this->template('informacion')->id]);
            $this->assertFalse($this->order->hasCurrentConsent());
            $action = app(RegistrarResultadoOrden::class);
            expect(fn () => $action->handle($this->order, 'Prueba', []))->toThrow(ValidationException::class, __('consents.errors.required'));
            expect(fn () => DB::transaction(fn () => DB::table('clinical_orders')->where('id', $this->order->id)->update(['status' => 'completed'])))
                ->toThrow(QueryException::class);
            $this->assertSame(0, $this->order->diagnosticReports()->count());
            $this->assertSame('ordered', $this->order->refresh()->status);
            $this->register();
            $this->assertTrue($this->order->hasCurrentConsent());
            $action->handle($this->order, 'Prueba', []);
            $this->assertSame('completed', $this->order->refresh()->status);
            $this->assertSame(1, $this->order->diagnosticReports()->count());
        });
    }

    public function test_revocar_el_rechazo_no_reactiva_una_autorizacion_anterior(): void
    {
        $this->scenario(function (): void {
            $this->requireConsent();
            $this->register();
            $refusal = $this->register(['consent_template_id' => $this->template('rechazo')->id]);
            $this->assertFalse($this->order->hasCurrentConsent());
            app(RevocarConsentimiento::class)->handle($this->doctor, $refusal, 'Prueba');
            $this->assertFalse($this->order->hasCurrentConsent());
            expect(fn () => app(RegistrarResultadoOrden::class)->handle($this->order, 'Prueba', []))->toThrow(ValidationException::class);
            $this->register();
            $this->assertTrue($this->order->hasCurrentConsent());
        });
    }

    public function test_revocacion_unica_con_motivo_conserva_el_original_y_audita_sin_texto_privado(): void
    {
        $this->scenario(function (): void {
            $consent = $this->register();
            $action = app(RevocarConsentimiento::class);
            expect(fn () => $action->handle($this->doctor, $consent, '  '))->toThrow(ValidationException::class);
            $revoked = $action->handle($this->doctor, $consent, 'Motivo privado QA');
            $this->assertTrue($consent->signed_at->eq($revoked->signed_at));
            $this->assertFalse($this->order->hasCurrentConsent());
            expect(fn () => $action->handle($this->doctor, $consent, 'Otro'))->toThrow(ValidationException::class);
            $audit = AuditEvent::query()->where('entity_name', 'patient_consents')->where('entity_id', $consent->id)
                ->where('operation', 'UPDATE')->sole();
            $this->assertSame($this->doctor->id, $audit->getAttribute('actor_user_id'));
            $this->assertTrue($audit->changed_fields['reason_recorded']);
            $this->assertStringNotContainsString('Motivo privado QA', $audit->toJson());
            $this->assertSame('Motivo privado QA', PatientConsent::query()->findOrFail($audit->getAttribute('entity_id'))->revocation_reason);
        });
    }

    public function test_constancia_desde_ficha_no_autoriza_orden_y_usa_edad_a_la_firma(): void
    {
        $this->scenario(function (): void {
            $this->patient->update(['birth_date' => today()->subYears(18)]);
            $data = [
                'consent_template_id' => $this->template->id,
                'signer' => 'paciente', 'paper_signed' => true, 'signed_at' => today()->subDay(),
            ];
            $action = app(RegistrarConsentimiento::class);
            expect(fn () => $action->handle($this->doctor, $this->patient, $data))
                ->toThrow(ValidationException::class, __('consents.errors.representative'));
            $consent = $action->handle($this->doctor, $this->patient, ['signed_at' => now()] + $data);
            $this->assertNull($consent->consultation_id);
            $this->assertNull($consent->clinical_order_id);
            $this->assertFalse($this->order->hasCurrentConsent());
        });
    }

    public function test_informe_y_constancia_esperan_el_mismo_bloqueo_de_orden_en_dos_conexiones(): void
    {
        $this->scenario(function (): void {
            // Usar solo el bloqueo de una fila semilla visible desde ambas conexiones.
            $shared = ClinicalOrder::query()->whereKeyNot($this->order->id)->orderBy('id')->firstOrFail();
            $other = DB::build(['name' => 'consent_locks'] + config('database.connections.pgsql'));
            $other->beginTransaction();
            try {
                $other->table('clinical_orders')->where('id', $shared->id)->lockForUpdate()->first();
                DB::statement("SET LOCAL lock_timeout = '200ms'");
                foreach ([
                    fn () => app(RegistrarResultadoOrden::class)->handle($shared, 'Prueba', []),
                    fn () => $this->register(['clinical_order_id' => $shared->id]),
                ] as $write) {
                    try {
                        $write();
                        $this->fail('Ambas acciones deben esperar el bloqueo de la orden.');
                    } catch (QueryException $error) {
                        $this->assertSame('55P03', $error->getCode());
                        $this->assertStringContainsString('for update', strtolower($error->getSql()));
                    }
                }
            } finally {
                $other->rollBack();
                DB::purge('consent_locks');
            }
        });
    }

    public function test_bd_impide_reescritura_borrado_truncado_y_rollback_con_datos(): void
    {
        $this->scenario(function (): void {
            $consent = $this->register();
            foreach ([
                fn () => $this->template('procedimiento'),
                fn () => $this->template->update(['body' => 'Reescritura']),
                fn () => $consent->update(['signer' => 'representante']),
                fn () => $consent->delete(),
                fn () => DB::statement('TRUNCATE patient_consents'),
            ] as $mutation) {
                expect(fn () => DB::transaction($mutation))->toThrow(QueryException::class);
            }
            $migration = require database_path('migrations/2026_12_25_204255_create_clinical_consents_tables.php');
            expect(fn () => $migration->down())->toThrow(LogicException::class);
            $this->assertSame('paciente', $consent->refresh()->signer);
        });
    }
}
