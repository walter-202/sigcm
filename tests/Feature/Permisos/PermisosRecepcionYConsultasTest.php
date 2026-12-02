<?php

declare(strict_types=1);

namespace Tests\Feature\Permisos;

use App\Enums\ConsultationStatus;
use App\Filament\Resources\MedicalConsultations\Pages\CreateMedicalConsultation;
use App\Filament\Resources\MedicalConsultations\Pages\ViewMedicalConsultation;
use App\Filament\Resources\Patients\Pages\ViewPatient;
use App\Filament\Resources\Patients\RelationManagers\AllergiesRelationManager;
use App\Filament\Resources\Patients\RelationManagers\ConditionsRelationManager;
use App\Filament\Resources\Patients\RelationManagers\DocumentsRelationManager;
use App\Filament\Resources\Patients\RelationManagers\MedicationsRelationManager;
use App\Models\ClinicalDocument;
use App\Models\Doctor;
use App\Models\MedicalConsultation;
use App\Models\Patient;
use App\Models\PatientAllergy;
use App\Models\PatientCondition;
use App\Models\PatientMedication;
use App\Models\User;
use App\Policies\MedicalConsultationPolicy;
use App\Services\SigcmDatabaseService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Carril SEGURIDAD (#4 y #5): acceso de recepción a datos clínicos desde la
 * ficha del paciente y firma de consultas atada al médico conectado.
 *
 * Sigue la convención del repo: PostgreSQL real con transacción explícita.
 */
class PermisosRecepcionYConsultasTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        DB::purge('pgsql_asistente');
    }

    // ------------------------------------------------------------------
    // Issue #4 · recepción no registra datos clínicos desde la ficha
    // ------------------------------------------------------------------

    public function test_recepcion_no_registra_alergias_diagnosticos_ni_medicacion(): void
    {
        $this->transactional(function (): void {
            $recepcion = $this->userWithRole('recepcion@sigcm.local', 'recepcion');
            $patient = Patient::query()->orderBy('id')->firstOrFail();

            $this->actingAs($recepcion);

            Livewire::test(AllergiesRelationManager::class, [
                'ownerRecord' => $patient,
                'pageClass' => ViewPatient::class,
            ])
                ->assertOk()
                ->assertTableActionHidden('create')
                ->assertTableActionHidden('edit');

            $this->assertFalse($recepcion->can('create', PatientAllergy::class));
            $this->assertFalse($recepcion->can('create', PatientCondition::class));
            $this->assertFalse($recepcion->can('create', PatientMedication::class));
            $this->assertFalse($recepcion->can('create', ClinicalDocument::class));
        });
    }

    public function test_recepcion_no_crea_alergia_por_livewire(): void
    {
        $this->transactional(function (): void {
            $recepcion = $this->userWithRole('recepcion@sigcm.local', 'recepcion');
            $patient = Patient::query()->orderBy('id')->firstOrFail();
            $substance = 'Alergia inyectada por recepción '.uniqid();

            $this->actingAs($recepcion);

            // La acción existe pero está bloqueada: montarla no la abre y llamarla
            // no escribe nada. Es el equivalente a un `callTableAction('create')`
            // manipulado desde Livewire.
            $component = Livewire::test(AllergiesRelationManager::class, [
                'ownerRecord' => $patient,
                'pageClass' => ViewPatient::class,
            ])
                ->assertTableActionHidden('create')
                ->mountTableAction('create')
                ->callMountedTableAction();

            $this->assertEmpty($component->instance()->mountedActions);
            $this->assertSame(0, PatientAllergy::query()->where('substance', $substance)->count());
        });
    }

    public function test_recepcion_solo_ve_alergias_en_la_ficha_y_no_las_pestanas_clinicas(): void
    {
        $this->transactional(function (): void {
            $recepcion = $this->userWithRole('recepcion@sigcm.local', 'recepcion');
            $patient = Patient::query()->orderBy('id')->firstOrFail();

            $this->actingAs($recepcion);

            $this->assertTrue(AllergiesRelationManager::canViewForRecord($patient, ViewPatient::class));
            $this->assertFalse(ConditionsRelationManager::canViewForRecord($patient, ViewPatient::class));
            $this->assertFalse(MedicationsRelationManager::canViewForRecord($patient, ViewPatient::class));
            $this->assertFalse(DocumentsRelationManager::canViewForRecord($patient, ViewPatient::class));

            $visibleManagers = Livewire::test(ViewPatient::class, ['record' => $patient->getRouteKey()])
                ->assertOk()
                ->assertSee(__('sigcm.patients.allergies_tab'))
                ->instance()
                ->getRelationManagers();

            $this->assertContains(AllergiesRelationManager::class, $visibleManagers);
            $this->assertNotContains(ConditionsRelationManager::class, $visibleManagers);
            $this->assertNotContains(MedicationsRelationManager::class, $visibleManagers);
            $this->assertNotContains(DocumentsRelationManager::class, $visibleManagers);

            $this->get("/admin/patients/{$patient->id}")
                ->assertOk()
                ->assertDontSee(__('sigcm.patients.medications_tab'))
                ->assertDontSee(__('sigcm.patients.documents_tab'));
        });
    }

    public function test_medico_sigue_registrando_alergias(): void
    {
        $this->transactional(function (): void {
            $medico = $this->userWithRole('medico@sigcm.local', 'medico');
            $patient = Patient::query()->orderBy('id')->firstOrFail();
            $substance = 'Alergia registrada por médico '.uniqid();

            $this->actingAs($medico);

            Livewire::test(AllergiesRelationManager::class, [
                'ownerRecord' => $patient,
                'pageClass' => ViewPatient::class,
            ])->callTableAction('create', data: [
                'substance' => $substance,
                'reaction' => 'Urticaria',
                'severity' => 'severe',
                'verification_status' => 'confirmed',
                'clinical_status' => 'active',
            ])->assertHasNoTableActionErrors();

            $this->assertSame(1, PatientAllergy::query()
                ->where('patient_id', $patient->id)
                ->where('substance', $substance)
                ->count());
        });
    }

    // ------------------------------------------------------------------
    // Issue #5 · la consulta queda atada al médico conectado
    // ------------------------------------------------------------------

    public function test_consulta_queda_a_nombre_del_medico_que_la_registra(): void
    {
        $this->transactional(function (): void {
            $medico = $this->userWithRole('medico@sigcm.local', 'medico');
            $ownDoctor = $this->doctorFor($medico);
            $otherDoctorId = (int) Doctor::query()->whereKeyNot($ownDoctor->id)->value('id');
            $patient = Patient::query()->orderBy('id')->firstOrFail();
            $complaint = 'Consulta con médico forzado '.uniqid();

            $this->actingAs($medico);

            Livewire::test(CreateMedicalConsultation::class)
                ->fillForm([
                    'patient_id' => $patient->id,
                    'doctor_id' => $otherDoctorId,
                    'occurred_at' => now()->subMinutes(5)->format('Y-m-d H:i:s'),
                    'chief_complaint' => $complaint,
                ])
                ->call('create')
                ->assertHasNoFormErrors();

            $consultation = MedicalConsultation::query()
                ->where('chief_complaint', $complaint)
                ->firstOrFail();

            $this->assertSame($ownDoctor->id, $consultation->doctor_id);
            $this->assertNotSame($otherDoctorId, $consultation->doctor_id);
        });
    }

    public function test_medico_no_firma_ni_edita_borrador_de_otro_medico(): void
    {
        $this->transactional(function (): void {
            $medico = $this->userWithRole('medico@sigcm.local', 'medico');
            $ownDoctor = $this->doctorFor($medico);
            $otherDoctor = Doctor::query()->whereKeyNot($ownDoctor->id)->firstOrFail();
            $patient = Patient::query()->orderBy('id')->firstOrFail();

            $foreignDraft = MedicalConsultation::factory()->create([
                'patient_id' => $patient->id,
                'doctor_id' => $otherDoctor->id,
                'status' => ConsultationStatus::Draft,
                'chief_complaint' => 'Borrador de otro médico',
            ]);

            $this->assertFalse($medico->can('update', $foreignDraft));
            $this->assertFalse($medico->can('delete', $foreignDraft));
            $this->assertFalse(MedicalConsultationPolicy::allowsSign($medico, $foreignDraft));

            $this->actingAs($medico)
                ->get("/admin/medical-consultations/{$foreignDraft->id}/edit")
                ->assertForbidden();

            Livewire::test(ViewMedicalConsultation::class, ['record' => $foreignDraft->getRouteKey()])
                ->assertActionHidden('firmarConsulta');

            $this->assertFirmaRechazada($foreignDraft, $medico);
        });
    }

    public function test_usuario_sin_perfil_medico_no_firma_consultas(): void
    {
        $this->transactional(function (): void {
            $admin = $this->userWithRole('admin@sigcm.local', 'super_admin');
            $doctor = Doctor::query()->orderBy('id')->firstOrFail();
            $patient = Patient::query()->orderBy('id')->firstOrFail();

            $this->assertNull(MedicalConsultationPolicy::doctorIdFor($admin));
            $this->assertFalse(MedicalConsultationPolicy::hasSignOnBehalfPermission($admin));

            $draft = MedicalConsultation::factory()->create([
                'patient_id' => $patient->id,
                'doctor_id' => $doctor->id,
                'status' => ConsultationStatus::Draft,
                'chief_complaint' => 'Borrador sin firmante médico',
            ]);

            // `can('sign')` no sirve aquí: el `Gate::before` de Shield concede
            // todo a super_admin. La UI y el servicio usan la Policy directo.
            $this->assertFalse(MedicalConsultationPolicy::allowsSign($admin, $draft));

            $this->actingAs($admin);

            Livewire::test(ViewMedicalConsultation::class, ['record' => $draft->getRouteKey()])
                ->assertActionHidden('firmarConsulta');

            $this->assertFirmaRechazada($draft, $admin);
        });
    }

    public function test_super_admin_con_permiso_especifico_firma_a_nombre_de_un_medico(): void
    {
        $this->transactional(function (): void {
            $admin = $this->userWithRole('admin@sigcm.local', 'super_admin');
            $doctor = Doctor::query()->orderBy('id')->firstOrFail();
            $patient = Patient::query()->orderBy('id')->firstOrFail();

            Permission::firstOrCreate([
                'name' => MedicalConsultationPolicy::SIGN_ON_BEHALF_PERMISSION,
                'guard_name' => 'web',
            ]);
            $admin->givePermissionTo(MedicalConsultationPolicy::SIGN_ON_BEHALF_PERMISSION);
            $admin->refresh();

            $draft = MedicalConsultation::factory()->create([
                'patient_id' => $patient->id,
                'doctor_id' => $doctor->id,
                'status' => ConsultationStatus::Draft,
                'chief_complaint' => 'Borrador para firma delegada',
            ]);

            $this->assertTrue(MedicalConsultationPolicy::hasSignOnBehalfPermission($admin));
            $this->assertTrue(MedicalConsultationPolicy::allowsSign($admin, $draft));

            app(SigcmDatabaseService::class)->firmarConsultaExistente(
                consultation: $draft,
                actorUserId: (int) $admin->id,
                episodeTitle: 'Firma delegada de super_admin',
            );

            $this->assertSame(ConsultationStatus::Signed, $draft->fresh()?->status);
        });
    }

    public function test_medico_con_perfil_firma_su_propio_borrador(): void
    {
        $this->transactional(function (): void {
            $medico = $this->userWithRole('medico@sigcm.local', 'medico');
            $ownDoctor = $this->doctorFor($medico);
            $patient = Patient::query()->orderBy('id')->firstOrFail();

            $draft = MedicalConsultation::factory()->create([
                'patient_id' => $patient->id,
                'doctor_id' => $ownDoctor->id,
                'status' => ConsultationStatus::Draft,
                'chief_complaint' => 'Borrador propio del médico',
            ]);

            $this->assertTrue(MedicalConsultationPolicy::allowsSign($medico, $draft));

            $this->actingAs($medico);

            Livewire::test(ViewMedicalConsultation::class, ['record' => $draft->getRouteKey()])
                ->callAction('firmarConsulta', data: [
                    'episode_title' => 'Episodio del médico tratante',
                ])
                ->assertNotified('Consulta firmada y expediente actualizado');

            $this->assertSame(ConsultationStatus::Signed, $draft->fresh()?->status);
        });
    }

    public function test_servicio_no_registra_consulta_a_nombre_de_otro_medico(): void
    {
        $this->transactional(function (): void {
            $medico = $this->userWithRole('medico@sigcm.local', 'medico');
            $ownDoctor = $this->doctorFor($medico);
            $otherDoctor = Doctor::query()->whereKeyNot($ownDoctor->id)->firstOrFail();
            $patient = Patient::query()->orderBy('id')->firstOrFail();
            $complaint = 'Consulta cruzada desde el servicio '.uniqid();

            $this->expectException(InvalidArgumentException::class);

            try {
                app(SigcmDatabaseService::class)->registrarYFirmarConsultaSegura([
                    'patient_id' => $patient->id,
                    'doctor_id' => $otherDoctor->id,
                    'chief_complaint' => $complaint,
                ], (int) $medico->id);
            } finally {
                $this->assertSame(0, MedicalConsultation::query()
                    ->where('chief_complaint', $complaint)
                    ->count());
            }
        });
    }

    private function assertFirmaRechazada(MedicalConsultation $consultation, User $actor): void
    {
        try {
            app(SigcmDatabaseService::class)->firmarConsultaExistente(
                consultation: $consultation,
                actorUserId: (int) $actor->id,
                episodeTitle: 'Intento de firma no autorizado',
            );

            $this->fail('La firma debió ser rechazada para un actor que no es el médico tratante.');
        } catch (InvalidArgumentException) {
            $this->assertSame(ConsultationStatus::Draft, $consultation->fresh()?->status);
        }
    }

    /**
     * Envuelve la prueba en una transacción de PostgreSQL y la revierte, igual
     * que el resto de pruebas de integración del repositorio.
     */
    private function transactional(callable $test): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $test();
        } finally {
            $connection->rollBack();
        }
    }

    private function userWithRole(string $email, string $role): User
    {
        $user = User::query()->where('email', $email)->firstOrFail();
        $user->syncRoles([$role]);

        return $user->refresh();
    }

    /**
     * La cuenta demo `medico@sigcm.local` no viene vinculada a un perfil médico;
     * se vincula uno existente para poder probar la regla de autoría.
     */
    private function doctorFor(User $user): Doctor
    {
        $doctor = Doctor::query()->orderBy('id')->firstOrFail();

        $doctor->update(['user_id' => $user->id]);

        return $doctor->refresh();
    }
}
