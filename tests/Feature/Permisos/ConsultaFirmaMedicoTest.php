<?php

declare(strict_types=1);

namespace Tests\Feature\Permisos;

use App\Actions\Clinical\FirmarConsulta;
use App\Actions\Clinical\RegistrarYFirmarConsulta;
use App\Enums\ConsultationStatus;
use App\Filament\Resources\MedicalConsultations\Pages\CreateMedicalConsultation;
use App\Filament\Resources\MedicalConsultations\Pages\ViewMedicalConsultation;
use App\Models\ConsultationDiagnosis;
use App\Models\Doctor;
use App\Models\MedicalConsultation;
use App\Models\Patient;
use App\Models\User;
use App\Policies\MedicalConsultationPolicy;
use App\Support\Security\SignatureReauthGuard;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Issue #5: la consulta médica queda atada al médico conectado. Nadie registra,
 * edita ni firma a nombre de otro médico sin el permiso de firma delegada.
 *
 * Sigue la convención del repo: PostgreSQL real con transacción explícita.
 */
class ConsultaFirmaMedicoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        DB::purge('pgsql_asistente');
    }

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

            ConsultationDiagnosis::query()->create([
                'consultation_id' => $draft->id,
                'code_system' => 'CIE-10',
                'code' => 'I10',
                'diagnosis_text' => 'Hipertensión arterial esencial',
                'certainty' => 'confirmed',
                'is_primary' => true,
                'created_at' => now(),
            ]);

            $this->assertTrue(MedicalConsultationPolicy::allowsSign($medico, $draft));

            $this->actingAs($medico);
            SignatureReauthGuard::markConfirmed();

            Livewire::test(ViewMedicalConsultation::class, ['record' => $draft->getRouteKey()])
                ->callAction('firmarConsulta', data: [
                    'episode_title' => 'Episodio del médico tratante',
                ])
                ->assertNotified('Consulta firmada y expediente actualizado');

            $this->assertSame(ConsultationStatus::Signed, $draft->fresh()?->status);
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
                app(RegistrarYFirmarConsulta::class)->handle([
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

            ConsultationDiagnosis::query()->create([
                'consultation_id' => $draft->id,
                'code_system' => 'CIE-10',
                'code' => 'I10',
                'diagnosis_text' => 'Hipertensión arterial esencial',
                'certainty' => 'confirmed',
                'is_primary' => true,
                'created_at' => now(),
            ]);

            $this->assertTrue(MedicalConsultationPolicy::hasSignOnBehalfPermission($admin));
            $this->assertTrue(MedicalConsultationPolicy::allowsSign($admin, $draft));

            app(FirmarConsulta::class)->handle(
                consultation: $draft,
                actorUserId: (int) $admin->id,
                episodeTitle: 'Firma delegada de super_admin',
            );

            $this->assertSame(ConsultationStatus::Signed, $draft->fresh()?->status);
        });
    }

    private function assertFirmaRechazada(MedicalConsultation $consultation, User $actor): void
    {
        try {
            app(FirmarConsulta::class)->handle(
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
     * Devuelve el perfil médico de la cuenta, vinculándolo si aún no lo tiene.
     * El seeder demo ya trae el vínculo; aquí se tolera una base sin sembrar.
     */
    private function doctorFor(User $user): Doctor
    {
        if ($user->doctor !== null) {
            return $user->doctor;
        }

        $doctor = Doctor::query()->orderBy('id')->firstOrFail();

        $doctor->update(['user_id' => $user->id]);

        return $doctor->refresh();
    }
}
