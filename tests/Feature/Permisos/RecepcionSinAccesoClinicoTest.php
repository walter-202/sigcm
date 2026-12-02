<?php

declare(strict_types=1);

namespace Tests\Feature\Permisos;

use App\Filament\Resources\Patients\Pages\ViewPatient;
use App\Filament\Resources\Patients\RelationManagers\AllergiesRelationManager;
use App\Filament\Resources\Patients\RelationManagers\ConditionsRelationManager;
use App\Filament\Resources\Patients\RelationManagers\DocumentsRelationManager;
use App\Filament\Resources\Patients\RelationManagers\MedicationsRelationManager;
use App\Filament\Resources\Patients\RelationManagers\PatientClinicalOrdersRelationManager;
use App\Filament\Resources\Patients\RelationManagers\PatientPrescriptionsRelationManager;
use App\Filament\Resources\Patients\RelationManagers\PatientReferralsRelationManager;
use App\Models\ClinicalDocument;
use App\Models\Patient;
use App\Models\PatientAllergy;
use App\Models\PatientCondition;
use App\Models\PatientMedication;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Issue #4: recepción no ve ni registra datos clínicos desde la ficha del
 * paciente. Las alergias quedan visibles en solo lectura como aviso de
 * seguridad; condiciones, medicación y documentos clínicos no se muestran.
 *
 * Sigue la convención del repo: PostgreSQL real con transacción explícita.
 */
class RecepcionSinAccesoClinicoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        DB::purge('pgsql_asistente');
    }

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
            $this->assertFalse(PatientPrescriptionsRelationManager::canViewForRecord($patient, ViewPatient::class));
            $this->assertFalse(PatientClinicalOrdersRelationManager::canViewForRecord($patient, ViewPatient::class));
            $this->assertFalse(PatientReferralsRelationManager::canViewForRecord($patient, ViewPatient::class));

            $visibleManagers = Livewire::test(ViewPatient::class, ['record' => $patient->getRouteKey()])
                ->assertOk()
                ->assertSee(__('sigcm.patients.allergies_tab'))
                ->instance()
                ->getRelationManagers();

            $this->assertContains(AllergiesRelationManager::class, $visibleManagers);
            $this->assertNotContains(ConditionsRelationManager::class, $visibleManagers);
            $this->assertNotContains(MedicationsRelationManager::class, $visibleManagers);
            $this->assertNotContains(DocumentsRelationManager::class, $visibleManagers);
            $this->assertNotContains(PatientPrescriptionsRelationManager::class, $visibleManagers);
            $this->assertNotContains(PatientClinicalOrdersRelationManager::class, $visibleManagers);
            $this->assertNotContains(PatientReferralsRelationManager::class, $visibleManagers);

            $this->get("/admin/patients/{$patient->id}")
                ->assertOk()
                ->assertDontSee(__('sigcm.patients.medications_tab'))
                ->assertDontSee(__('sigcm.patients.documents_tab'))
                ->assertDontSee(__('sigcm.patients.clinical_orders_tab'))
                ->assertDontSee(__('sigcm.patients.cards.chronic_conditions'))
                ->assertDontSee(__('sigcm.patients.cards.clinical_record'))
                ->assertDontSee(__('sigcm.patients.cards.last_consultation'));
        });
    }

    public function test_recepcion_no_ve_datos_clinicos_concretos_en_la_ficha(): void
    {
        $this->transactional(function (): void {
            $recepcion = $this->userWithRole('recepcion@sigcm.local', 'recepcion');
            $medico = $this->userWithRole('medico@sigcm.local', 'medico');
            $admin = $this->userWithRole('admin@sigcm.local', 'super_admin');

            // Paciente 1: tiene antecedente quirúrgico, condición crónica,
            // orden de laboratorio, interconsulta y consulta con médico.
            $patient = Patient::query()->with(['clinicalRecord', 'conditions'])->findOrFail(1);
            $surgicalHistory = (string) $patient->clinicalRecord?->surgical_history;
            $conditionDisplay = (string) $patient->conditions->first()?->display;

            $clinicalOrderTitle = (string) DB::connection('pgsql')
                ->table('clinical_orders')
                ->join('medical_consultations', 'medical_consultations.id', '=', 'clinical_orders.consultation_id')
                ->where('medical_consultations.patient_id', $patient->id)
                ->value('clinical_orders.title');

            $referralSpecialty = (string) DB::connection('pgsql')
                ->table('referrals')
                ->join('medical_consultations', 'medical_consultations.id', '=', 'referrals.consultation_id')
                ->where('medical_consultations.patient_id', $patient->id)
                ->value('referrals.specialty_or_service');

            $this->assertNotSame('', $surgicalHistory);
            $this->assertNotSame('', $conditionDisplay);
            $this->assertNotSame('', $clinicalOrderTitle);
            $this->assertNotSame('', $referralSpecialty);

            // Recepción: sin antecedentes, condiciones, órdenes ni interconsultas.
            $this->actingAs($recepcion)
                ->get("/admin/patients/{$patient->id}")
                ->assertOk()
                ->assertDontSee($surgicalHistory)
                ->assertDontSee($conditionDisplay)
                ->assertDontSee($clinicalOrderTitle)
                ->assertDontSee($referralSpecialty)
                ->assertDontSee(__('sigcm.actions.open_clinical_record'));

            // Médico y super_admin: sí ven esos datos clínicos.
            foreach ([$medico, $admin] as $clinicalUser) {
                $this->flushSession();
                $this->actingAs($clinicalUser)
                    ->get("/admin/patients/{$patient->id}")
                    ->assertOk()
                    ->assertSee($surgicalHistory)
                    ->assertSee($conditionDisplay);
            }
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
}
