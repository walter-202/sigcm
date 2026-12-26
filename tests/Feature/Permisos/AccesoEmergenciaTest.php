<?php

declare(strict_types=1);

namespace Tests\Feature\Permisos;

use App\Filament\Pages\AccesosClinicos;
use App\Filament\Resources\Patients\Pages\ViewPatient;
use App\Models\AccessEvent;
use App\Models\ClinicalRecord;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\PatientAllergy;
use App\Models\PatientMedication;
use App\Models\Site;
use App\Models\User;
use App\Support\Audit\EmergencyAccess;
use App\Support\Sites\CurrentSite;
use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class AccesoEmergenciaTest extends TestCase
{
    private const string REASON = 'Atención urgente durante la guardia nocturna';

    private User $doctor;

    private Patient $patient;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        Filament::setCurrentPanel('admin');
        DB::beginTransaction();
        $this->beforeApplicationDestroyed(static fn () => DB::rollBack());
        $this->doctor = User::whereEmail('medico@sigcm.local')->firstOrFail();
        $this->actingAs($this->doctor);
        app(CurrentSite::class)->set($this->doctor->sites()->firstOrFail()->id);
        $this->patient = Patient::factory()->create();
        $this->url = route('sigcm.emergency.patient', $this->patient);
    }

    public function test_solo_un_medico_con_permiso_explicito_incluso_si_es_superadministrador(): void
    {
        $this->assertArrayHasKey('SignOnBehalf:MedicalConsultation', FilamentShield::getCustomPermissions());
        $this->assertArrayHasKey('break_glass', FilamentShield::getCustomPermissions());
        $this->assertSame(0, Role::permission('break_glass')->count());
        $this->assertFalse(EmergencyAccess::allowed($this->doctor, $this->patient));
        $this->doctor->assignRole('super_admin');
        $this->assertFalse(EmergencyAccess::allowed($this->doctor, $this->patient));
        Livewire::test(ViewPatient::class, ['record' => $this->patient->id])->assertActionHidden('accesoEmergencia');
        $this->doctor->syncRoles(['recepcion']);
        $this->doctor->givePermissionTo('break_glass');
        $this->assertFalse(EmergencyAccess::allowed($this->doctor, $this->patient));
        $this->doctor->assignRole('medico');
        $this->assertFalse(EmergencyAccess::allowed($this->doctor, $this->patient));
        $reception = User::whereEmail('recepcion@sigcm.local')->firstOrFail();
        $reception->givePermissionTo('break_glass');
        $this->assertFalse(EmergencyAccess::allowed($reception, $this->patient));
        $this->actingAs($reception)->get($this->url)->assertForbidden();
    }

    public function test_el_formulario_exige_justificacion_y_la_concesion_notifica_audita_y_caduca(): void
    {
        $this->freezeTime();
        $admin = User::whereEmail('admin@sigcm.local')->firstOrFail();
        $before = $admin->notifications()->count();
        $this->doctor->givePermissionTo('break_glass');
        $this->get($this->url)->assertForbidden();
        Livewire::test(ViewPatient::class, ['record' => $this->patient->id])
            ->assertActionVisible('accesoEmergencia')
            ->callAction('accesoEmergencia', ['reason' => 'Motivo                    corto'])
            ->assertHasActionErrors(['reason' => 'min']);
        $this->assertDatabaseMissing('access_events', ['action' => 'grant', 'patient_id' => $this->patient->id]);
        Livewire::test(ViewPatient::class, ['record' => $this->patient->id])
            ->callAction('accesoEmergencia', ['reason' => self::REASON])->assertHasNoActionErrors()->assertRedirect($this->url);
        $this->assertSame($before + 1, $admin->notifications()->count());
        $notice = $admin->notifications()->get()->firstWhere('data.title', __('accesos.emergency'));
        $this->assertNotNull($notice);
        $this->assertStringNotContainsString(self::REASON, $notice->toJson(JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString($this->patient->full_name, $notice->toJson(JSON_UNESCAPED_UNICODE));

        $this->withHeader('User-Agent', 'Prueba QA')->get($this->url)->assertOk()->assertDontSee(self::REASON);
        $this->travel(59)->minutes();
        $this->get($this->url)->assertOk();
        $this->travel(1)->minutes();
        $this->get($this->url)->assertForbidden();
        $events = AccessEvent::where('patient_id', $this->patient->id)->where('emergency', true)->orderBy('id')->get();
        $this->assertSame(['grant', 'view', 'view'], $events->pluck('action')->all());
        $this->assertSame([self::REASON], $events->pluck('reason')->unique()->all());
        $this->assertSame('Prueba QA', $events[1]->user_agent);
        $this->assertNotNull($events[1]->ip_address);
        $this->actingAs($admin);
        Livewire::test(AccesosClinicos::class)->filterTable('emergency', true)->assertCanSeeTableRecords($events)
            ->filterTable('emergency', false)->assertCanNotSeeTableRecords($events);
    }

    public function test_solo_expone_resumen_del_paciente_y_no_amplia_permisos_ordinarios(): void
    {
        Role::findByName('medico')->revokePermissionTo(['View:ClinicalRecord', 'Update:ClinicalRecord']);
        $this->doctor->givePermissionTo('break_glass');
        $record = ClinicalRecord::factory()->create([
            'patient_id' => $this->patient->id, 'medical_history' => 'Antecedente sintético',
            'family_history' => 'Privado familiar', 'social_history' => 'Privado social',
        ]);
        PatientAllergy::factory()->create(['patient_id' => $this->patient->id, 'substance' => 'Alérgeno QA']);
        PatientMedication::factory()->create(['patient_id' => $this->patient->id, 'medication_name' => 'Medicación QA']);
        EmergencyAccess::grant($this->doctor, $this->patient, self::REASON);
        $this->get($this->url)->assertOk()->assertSee('Antecedente sintético')->assertSee('Alérgeno QA')
            ->assertSee('Medicación QA')->assertDontSee('Privado familiar')->assertDontSee('Privado social')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertFalse($this->doctor->can('view', $record));
        $this->assertFalse($this->doctor->can('update', $record));
        $this->get(route('sigcm.emergency.patient', Patient::factory()->create()))->assertForbidden();
        $this->doctor->revokePermissionTo('break_glass');
        $this->get($this->url)->assertForbidden();
    }

    public function test_finalizar_solo_revoca_la_concesion_vigente_del_paciente_y_conserva_la_sesion(): void
    {
        $this->doctor->givePermissionTo('break_glass');
        $site = app(CurrentSite::class)->id();
        $url = route('sigcm.emergency.end', $this->patient);
        EmergencyAccess::grant($this->doctor, $this->patient, self::REASON);
        $stale = EmergencyAccess::authorizeRead($this->doctor, $this->patient);
        EmergencyAccess::grant($this->doctor, $this->patient, self::REASON);
        $grant = EmergencyAccess::authorizeRead($this->doctor, $this->patient);
        $this->get($this->url)->assertOk()->assertSee(__('accesos.end'))->assertSee($url);
        $this->post($url, ['grant_id' => $stale->id])->assertForbidden();
        $this->post(route('sigcm.emergency.end', Patient::factory()->create()), ['grant_id' => $grant->id])->assertForbidden();
        $this->get($this->url)->assertOk();
        $this->post($url, ['grant_id' => $grant->id])->assertRedirect();
        $this->assertAuthenticatedAs($this->doctor);
        $this->assertSame($site, app(CurrentSite::class)->id());
        $this->get($this->url)->assertForbidden();
    }

    public function test_el_acceso_depende_de_la_sede_actor_sesion_estado_y_plazo_configurado(): void
    {
        config(['sigcm.break_glass_minutes' => 3]);
        $site = Site::factory()->create();
        $this->doctor->sites()->attach($site);
        $this->doctor->doctor->sites()->attach($site);
        $this->doctor->givePermissionTo('break_glass');
        $current = app(CurrentSite::class);
        $original = $current->id();
        EmergencyAccess::grant($this->doctor, $this->patient, self::REASON);
        $current->set($site->id);
        $this->get($this->url)->assertForbidden();
        $current->set($original);
        $this->get($this->url)->assertOk();
        $other = User::factory()->create();
        $other->assignRole('medico')->givePermissionTo('break_glass');
        $other->sites()->attach($original);
        Doctor::factory()->create(['user_id' => $other->id])->sites()->sync([$original]);
        $this->assertTrue(EmergencyAccess::allowed($other, $this->patient));
        $this->actingAs($other)->get($this->url)->assertForbidden();
        $this->actingAs($this->doctor);
        $this->travel(3)->minutes();
        $this->get($this->url)->assertForbidden();
        EmergencyAccess::grant($this->doctor, $this->patient, self::REASON);
        $this->doctor->doctor->update(['is_active' => false]);
        $this->get($this->url)->assertForbidden();
        $this->doctor->doctor->update(['is_active' => true]);
        session()->flush();
        $current->set($original);
        $this->get($this->url)->assertForbidden();
    }
}
