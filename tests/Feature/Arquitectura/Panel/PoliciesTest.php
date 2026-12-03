<?php

declare(strict_types=1);

namespace Tests\Feature\Arquitectura\Panel;

use App\Models\AppointmentReschedule;
use App\Models\CareEpisode;
use App\Models\ClinicalDocument;
use App\Models\ClinicalOrder;
use App\Models\ConsultationAmendment;
use App\Models\FollowUpPlan;
use App\Models\Patient;
use App\Models\PatientAllergy;
use App\Models\PatientCondition;
use App\Models\PatientMedication;
use App\Models\Referral;
use App\Models\User;
use App\Policies\ConsultationAmendmentPolicy;
use App\Policies\PatientConditionPolicy;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Issue #57: cada modelo clínico y de agenda tiene Policy con permisos de Shield.
 * Decisión D4: recepción ve alergias en solo lectura y no accede a condiciones,
 * medicación, documentos clínicos ni antecedentes.
 */
class PoliciesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        DB::purge('pgsql_asistente');

        $this->seed(RolesAndPermissionsSeeder::class);
    }

    /**
     * @param  callable(): void  $test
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

    public function test_cada_modelo_clinico_tiene_policy_propia(): void
    {
        $models = [
            PatientAllergy::class => 'PatientAllergyPolicy',
            PatientCondition::class => 'PatientConditionPolicy',
            PatientMedication::class => 'PatientMedicationPolicy',
            ClinicalDocument::class => 'ClinicalDocumentPolicy',
            ClinicalOrder::class => 'ClinicalOrderPolicy',
            Referral::class => 'ReferralPolicy',
            FollowUpPlan::class => 'FollowUpPlanPolicy',
            CareEpisode::class => 'CareEpisodePolicy',
            ConsultationAmendment::class => 'ConsultationAmendmentPolicy',
            AppointmentReschedule::class => 'AppointmentReschedulePolicy',
        ];

        foreach ($models as $model => $policy) {
            expect(class_exists($model))->toBeTrue()
                ->and(class_exists('App\\Policies\\'.$policy))->toBeTrue("Falta la Policy {$policy} para {$model}");
        }
    }

    public function test_recepcion_ve_alergias_solo_lectura_y_no_accede_a_datos_clinicos(): void
    {
        $this->transactional(function (): void {
            $recepcion = $this->userWithRole('recepcion@sigcm.local', 'recepcion');
            $allergy = PatientAllergy::query()->firstOrFail();

            // Alergias: consulta permitida, escritura prohibida.
            expect($recepcion->can('viewAny', PatientAllergy::class))->toBeTrue()
                ->and($recepcion->can('view', $allergy))->toBeTrue()
                ->and($recepcion->can('create', PatientAllergy::class))->toBeFalse()
                ->and($recepcion->can('update', $allergy))->toBeFalse();

            // Resto de datos clínicos: sin acceso alguno.
            expect($recepcion->can('viewAny', PatientCondition::class))->toBeFalse()
                ->and($recepcion->can('create', PatientCondition::class))->toBeFalse()
                ->and($recepcion->can('viewAny', PatientMedication::class))->toBeFalse()
                ->and($recepcion->can('viewAny', ClinicalDocument::class))->toBeFalse()
                ->and($recepcion->can('viewAny', ClinicalOrder::class))->toBeFalse()
                ->and($recepcion->can('viewAny', Referral::class))->toBeFalse()
                ->and($recepcion->can('viewAny', FollowUpPlan::class))->toBeFalse()
                ->and($recepcion->can('viewAny', CareEpisode::class))->toBeFalse()
                ->and($recepcion->can('viewAny', ConsultationAmendment::class))->toBeFalse();
        });
    }

    public function test_recepcion_consulta_el_historial_de_reprogramaciones_de_la_agenda(): void
    {
        $this->transactional(function (): void {
            $recepcion = $this->userWithRole('recepcion@sigcm.local', 'recepcion');
            $reschedule = AppointmentReschedule::query()->firstOrFail();

            expect($recepcion->can('viewAny', AppointmentReschedule::class))->toBeTrue()
                ->and($recepcion->can('view', $reschedule))->toBeTrue()
                // Es trazabilidad: nadie la escribe a mano, la genera el procedimiento.
                ->and($recepcion->can('create', AppointmentReschedule::class))->toBeFalse()
                ->and($recepcion->can('update', $reschedule))->toBeFalse();
        });
    }

    public function test_medico_accede_a_los_datos_clinicos_del_expediente(): void
    {
        $this->transactional(function (): void {
            $medico = $this->userWithRole('medico@sigcm.local', 'medico');

            expect($medico->can('viewAny', PatientCondition::class))->toBeTrue()
                ->and($medico->can('viewAny', PatientMedication::class))->toBeTrue()
                ->and($medico->can('viewAny', ClinicalDocument::class))->toBeTrue()
                ->and($medico->can('viewAny', ClinicalOrder::class))->toBeTrue()
                ->and($medico->can('viewAny', Referral::class))->toBeTrue()
                ->and($medico->can('viewAny', FollowUpPlan::class))->toBeTrue()
                ->and($medico->can('viewAny', CareEpisode::class))->toBeTrue()
                ->and($medico->can('viewAny', ConsultationAmendment::class))->toBeTrue()
                ->and($medico->can('create', ConsultationAmendment::class))->toBeTrue();
        });
    }

    public function test_super_admin_ve_todo_y_las_reglas_append_only_viven_en_el_modelo(): void
    {
        $this->transactional(function (): void {
            $admin = $this->userWithRole('admin@sigcm.local', 'super_admin');
            $condition = PatientCondition::query()->firstOrFail();

            // Shield define `super_admin` con intercept_gate: el Gate lo deja pasar
            // antes de consultar la Policy. La inmutabilidad clínica se garantiza en
            // la base (triggers append-only) y en la Policy, no con `can()` del admin.
            expect($admin->can('viewAny', PatientCondition::class))->toBeTrue()
                ->and($admin->can('update', $condition))->toBeTrue();

            $policy = new PatientConditionPolicy;
            $amendmentPolicy = new ConsultationAmendmentPolicy;

            expect($policy->delete($admin, $condition))->toBeFalse()
                ->and($amendmentPolicy->update($admin, ConsultationAmendment::query()->firstOrFail()))->toBeFalse()
                ->and($amendmentPolicy->delete($admin, ConsultationAmendment::query()->firstOrFail()))->toBeFalse();
        });
    }

    public function test_un_usuario_sin_rol_no_accede_a_nada_del_expediente(): void
    {
        $this->transactional(function (): void {
            $sinRol = User::factory()->create(['is_active' => true]);
            $patient = Patient::query()->firstOrFail();

            expect($sinRol->can('viewAny', PatientAllergy::class))->toBeFalse()
                ->and($sinRol->can('viewAny', PatientCondition::class))->toBeFalse()
                ->and($sinRol->can('viewAny', ClinicalOrder::class))->toBeFalse()
                ->and($sinRol->can('viewAny', AppointmentReschedule::class))->toBeFalse()
                ->and($sinRol->can('view', $patient))->toBeFalse();
        });
    }
}
