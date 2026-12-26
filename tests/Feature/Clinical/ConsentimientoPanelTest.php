<?php

declare(strict_types=1);

namespace Tests\Feature\Clinical;

use App\Filament\Clusters\Configuracion\Pages\ConsentTemplates;
use App\Filament\Clusters\Configuracion\Pages\PatientSettingsPage;
use App\Filament\Resources\MedicalConsultations\Pages\ViewMedicalConsultation;
use App\Filament\Resources\MedicalConsultations\RelationManagers\ClinicalOrdersRelationManager;
use App\Filament\Resources\Patients\Pages\ViewPatient;
use App\Filament\Resources\Patients\RelationManagers\ConsentsRelationManager;
use App\Models\ClinicalOrder;
use App\Models\ConsentTemplate;
use App\Models\MedicalConsultation;
use App\Models\Patient;
use App\Models\PatientConsent;
use App\Models\User;
use App\Support\Sites\CurrentSite;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

final class ConsentimientoPanelTest extends TestCase
{
    private Patient $patient;

    private ConsentTemplate $template;

    private MedicalConsultation $visit;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        Filament::setCurrentPanel('admin');
        DB::beginTransaction();
        $this->beforeApplicationDestroyed(static fn () => DB::rollBack());
        $doctor = User::whereEmail('medico@sigcm.local')->firstOrFail();
        $this->actingAs($doctor);
        app(CurrentSite::class)->set($doctor->sites()->firstOrFail()->id);
        $this->patient = Patient::factory()->create(['birth_date' => '1980-04-02']);
        $this->visit = MedicalConsultation::factory()->signed()->create([
            'patient_id' => $this->patient->id, 'doctor_id' => $doctor->doctor->id,
        ]);
        $this->template = ConsentTemplate::create([
            'code' => 'QA-ABC', 'title' => 'Prueba de información', 'body' => 'Contenido reservado <prueba>',
            'consent_type' => 'informacion', 'version' => 1, 'is_active' => true,
        ]);
    }

    /** @return array<string,mixed> */
    private function signature(): array
    {
        return [
            'consent_template_id' => $this->template->id, 'signer' => 'paciente',
            'paper_signed' => true, 'signed_at' => now()->subMinute()->format('Y-m-d H:i:s'),
        ];
    }

    public function test_consulta_adjunta_constancia_y_ficha_permanece_legible_tras_retiro_y_revocacion(): void
    {
        Livewire::test(ViewMedicalConsultation::class, ['record' => $this->visit->id])
            ->callAction('recordConsent', $this->signature())->assertHasNoActionErrors();
        $consent = PatientConsent::where('consultation_id', $this->visit->id)->sole();
        $this->template->update(['is_active' => false]);
        $history = Livewire::test(ConsentsRelationManager::class, ['ownerRecord' => $this->patient, 'pageClass' => ViewPatient::class])
            ->assertCanSeeTableRecords([$consent])
            ->mountTableAction('view', $consent);
        $this->assertStringContainsString('Contenido reservado', $history->instance()->getMountedTableActionForm()->toHtml());
        $history->unmountTableAction()
            ->callTableAction('revokeConsent', $consent, ['reason' => 'Revocación de prueba'])
            ->assertHasNoTableActionErrors();
        $this->assertSame('Revocación de prueba', $consent->refresh()->revocation_reason);
        $this->assertDatabaseHas('access_events', ['patient_id' => $this->patient->id, 'resource' => 'patient_consents']);
        $this->get(route('sigcm.print.consent', [$this->patient, $this->template]))->assertNotFound();
    }

    public function test_imprimir_formulario_no_equivale_a_firmar_y_se_registra_por_separado(): void
    {
        $url = route('sigcm.print.consent', [$this->patient, $this->template]);
        Livewire::test(ViewPatient::class, ['record' => $this->patient->id])
            ->callAction('prepareConsent', ['consent_template_id' => $this->template->id])->assertRedirect($url);
        $this->get($url)->assertOk()->assertSee('Contenido reservado <prueba>')->assertSee($this->patient->full_name)
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertDatabaseMissing('patient_consents', ['patient_id' => $this->patient->id]);
        $this->assertDatabaseHas('access_events', ['action' => 'print', 'patient_id' => $this->patient->id, 'record_id' => $this->template->id, 'resource' => 'consent_templates']);
        $other = Patient::factory()->create();
        $this->get(route('sigcm.print.consent', [$other, $this->template, 'visit' => $this->visit->id]))->assertNotFound();
    }

    public function test_ficha_exige_constancia_en_papel_y_no_altera_la_privacidad(): void
    {
        $before = $this->patient->privacy_consent_at;
        Livewire::test(ViewPatient::class, ['record' => $this->patient->id])
            ->callAction('recordConsent', [...$this->signature(), 'paper_signed' => false])->assertHasActionErrors(['paper_signed']);
        $this->assertDatabaseMissing('patient_consents', ['patient_id' => $this->patient->id]);
        Livewire::test(ViewPatient::class, ['record' => $this->patient->id])
            ->callAction('recordConsent', $this->signature())->assertHasNoActionErrors();
        $this->assertNull($this->patient->consents()->sole()->consultation_id);
        $this->assertEquals($before, $this->patient->refresh()->privacy_consent_at);
    }

    public function test_el_panel_avisa_antes_de_redactar_un_informe_sin_consentimiento_y_abre_tras_registro(): void
    {
        DB::table('settings')->where('group', 'patients')->where('name', 'consent_required_order_types')
            ->update(['payload' => json_encode(['lab'])]);
        $order = ClinicalOrder::factory()->create([
            'consultation_id' => $this->visit->id, 'status' => 'ordered', 'order_type' => 'lab', 'ordered_at' => now()->subHour(),
        ]);
        $manager = Livewire::test(ClinicalOrdersRelationManager::class, [
            'ownerRecord' => $this->visit, 'pageClass' => ViewMedicalConsultation::class,
        ]);
        $manager->mountTableAction('registrarInforme', $order)
            ->assertNotified(__('consents.errors.required'))->assertTableActionNotMounted('registrarInforme');
        $template = ConsentTemplate::create([
            'code' => 'QA-LAB', 'title' => 'Laboratorio de prueba', 'body' => 'Simulación',
            'consent_type' => 'procedimiento', 'version' => 1, 'is_active' => true,
        ]);
        Livewire::test(ViewMedicalConsultation::class, ['record' => $this->visit->id])
            ->callAction('recordConsent', [...$this->signature(), 'consent_template_id' => $template->id, 'clinical_order_id' => $order->id])
            ->assertHasNoActionErrors();
        $manager->mountTableAction('registrarInforme', $order)->assertActionMounted(TestAction::make('registrarInforme')->table($order));
    }

    public function test_el_error_de_representacion_se_muestra_en_el_campo_firmante_del_modal(): void
    {
        $this->patient->update(['birth_date' => now()->subYears(10)->toDateString()]);
        Livewire::test(ViewPatient::class, ['record' => $this->patient->id])
            ->callAction('recordConsent', $this->signature())->assertHasActionErrors(['signer']);
        $this->assertDatabaseMissing('patient_consents', ['patient_id' => $this->patient->id]);
    }

    public function test_recepcion_no_puede_acceder_a_la_constancia_ni_imprimir(): void
    {
        $this->actingAs(User::whereEmail('recepcion@sigcm.local')->firstOrFail());
        Livewire::test(ViewPatient::class, ['record' => $this->patient->id])
            ->assertActionHidden('recordConsent')->assertActionHidden('prepareConsent')
            ->assertDontSee('Contenido reservado');
        $this->assertFalse(ConsentsRelationManager::canViewForRecord($this->patient, ViewPatient::class));
        $this->get(route('sigcm.print.consent', [$this->patient, $this->template]))->assertForbidden();
        $this->get(ConsentTemplates::getUrl())->assertForbidden();
    }

    public function test_solo_configuracion_publica_y_retira_sin_editar_la_version_anterior(): void
    {
        $this->get(ConsentTemplates::getUrl())->assertForbidden();
        $this->actingAs(User::whereEmail('admin@sigcm.local')->firstOrFail());
        Livewire::test(ConsentTemplates::class)
            ->callTableAction('publishVersion', data: [
                'code' => 'QA-ABC', 'title' => 'Revisión', 'body' => 'Texto aprobado para pruebas',
                'consent_type' => 'informacion', 'version' => 2,
            ])->assertHasNoTableActionErrors()
            ->callTableAction('retireVersion', $this->template);
        $this->assertDatabaseHas('consent_templates', ['code' => 'QA-ABC', 'version' => 2, 'is_active' => true]);
        $this->assertFalse($this->template->refresh()->is_active);
        Livewire::test(PatientSettingsPage::class)->fillForm(['consent_required_order_types' => ['lab']])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame(['lab'], json_decode(DB::table('settings')->where('group', 'patients')
            ->where('name', 'consent_required_order_types')->value('payload'), true));
    }
}
