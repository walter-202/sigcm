<?php

declare(strict_types=1);

namespace Tests\Feature\Permisos;

use App\Enums\ConsultationStatus;
use App\Filament\Resources\MedicalConsultations\Pages\ViewMedicalConsultation;
use App\Filament\Resources\Patients\Pages\ViewPatient;
use App\Filament\Resources\Patients\RelationManagers\AllergiesRelationManager;
use App\Models\Appointment;
use App\Models\AuditEvent;
use App\Models\Doctor;
use App\Models\MedicalConsultation;
use App\Models\Patient;
use App\Models\PatientAllergy;
use App\Models\Site;
use App\Models\User;
use App\Support\Audit\ClinicalCrossSiteAccess;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * R6 · Auditoría de lectura clínica entre sedes.
 *
 * La consulta médica ya dejaba `READ`; el expediente del paciente (y sus
 * alergias, condiciones, medicación y documentos) no. Además, cada recarga
 * escribía otra fila: ahora hay una ventana de deduplicación.
 */
class AuditoriaClinicaEntreSedesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        DB::purge('pgsql_asistente');
        Filament::setCurrentPanel('admin');

        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'America/La_Paz'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @param  callable(): void  $test
     */
    private function enTransaccion(callable $test): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $test();
        } finally {
            $connection->rollBack();
        }
    }

    /**
     * @return array{central: Site, norte: Site}
     */
    private function sedes(): array
    {
        $central = Site::query()->orderBy('id')->firstOrFail();
        $norte = Site::query()->whereKeyNot($central->id)->firstOrFail();

        return ['central' => $central, 'norte' => $norte];
    }

    private function medicoDeNorte(): User
    {
        /** @var User $user */
        $user = User::query()->where('email', 'medico.norte@sigcm.local')->firstOrFail();
        $user->syncRoles(['medico']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user->refresh();
    }

    /**
     * Paciente con expediente en la sede indicada.
     *
     * @return array{patient: Patient, consultation: MedicalConsultation}
     */
    private function pacienteEn(Site $site): array
    {
        $doctor = Doctor::query()->orderBy('id')->firstOrFail();

        $appointment = Appointment::factory()->create([
            'patient_id' => Patient::query()->orderBy('id')->value('id'),
            'doctor_id' => $doctor->id,
            'site_id' => $site->id,
        ]);

        /** @var MedicalConsultation $consultation */
        $consultation = MedicalConsultation::factory()->signed()->create([
            'patient_id' => $appointment->patient_id,
            'doctor_id' => $doctor->id,
            'appointment_id' => $appointment->id,
            'chief_complaint' => 'Control en '.$site->name,
            'status' => ConsultationStatus::Signed,
        ]);

        /** @var Patient $patient */
        $patient = Patient::query()->findOrFail($appointment->patient_id);

        return ['patient' => $patient, 'consultation' => $consultation];
    }

    private function readEvents(string $entity, int $id): int
    {
        return AuditEvent::query()
            ->where('entity_name', $entity)
            ->where('entity_id', $id)
            ->where('operation', ClinicalCrossSiteAccess::OPERATION)
            ->count();
    }

    public function test_abrir_el_expediente_de_otra_sede_queda_auditado(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $medico = $this->medicoDeNorte();
            ['patient' => $patient] = $this->pacienteEn($sedes['central']);

            $this->actingAs($medico);

            Livewire::test(ViewPatient::class, ['record' => $patient->getKey()])->assertOk();

            $this->assertSame(
                1,
                $this->readEvents('patients', (int) $patient->getKey()),
                'Abrir el expediente ajeno debe dejar rastro.',
            );

            $event = AuditEvent::query()
                ->where('entity_name', 'patients')
                ->where('entity_id', $patient->getKey())
                ->where('operation', ClinicalCrossSiteAccess::OPERATION)
                ->firstOrFail();

            $this->assertSame((int) $medico->id, (int) $event->actor_user_id);
            $this->assertSame('cross_site_read', $event->changed_fields['access'] ?? null);
            $this->assertSame([(int) $sedes['central']->id], $event->changed_fields['record_site_ids'] ?? null);
        });
    }

    public function test_abrir_las_alergias_de_un_paciente_ajeno_queda_auditado(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $medico = $this->medicoDeNorte();
            ['patient' => $patient] = $this->pacienteEn($sedes['central']);

            PatientAllergy::factory()->create(['patient_id' => $patient->id]);

            $this->actingAs($medico);

            Livewire::test(AllergiesRelationManager::class, [
                'ownerRecord' => $patient,
                'pageClass' => ViewPatient::class,
            ])->assertOk();

            $this->assertSame(
                1,
                $this->readEvents('patient_allergies', (int) $patient->getKey()),
                'La relación clínica consultada también deja rastro.',
            );
        });
    }

    public function test_la_recarga_no_duplica_el_evento_de_lectura(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $medico = $this->medicoDeNorte();
            ['patient' => $patient] = $this->pacienteEn($sedes['central']);

            $this->actingAs($medico);

            Livewire::test(ViewPatient::class, ['record' => $patient->getKey()])->assertOk();
            Livewire::test(ViewPatient::class, ['record' => $patient->getKey()])->assertOk();
            Livewire::test(ViewPatient::class, ['record' => $patient->getKey()])->assertOk();

            $this->assertSame(
                1,
                $this->readEvents('patients', (int) $patient->getKey()),
                'Recargar dentro de la ventana no debe inflar la bitácora.',
            );

            // Pasada la ventana, una lectura nueva sí se registra.
            Carbon::setTestNow(now()->addMinutes(ClinicalCrossSiteAccess::DEDUP_MINUTES + 1));

            Livewire::test(ViewPatient::class, ['record' => $patient->getKey()])->assertOk();

            $this->assertSame(
                2,
                $this->readEvents('patients', (int) $patient->getKey()),
                'Pasada la ventana de deduplicación, la lectura se registra de nuevo.',
            );
        });
    }

    public function test_la_consulta_clinica_entre_sedes_tambien_se_deduplica(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $medico = $this->medicoDeNorte();
            ['consultation' => $consultation] = $this->pacienteEn($sedes['central']);

            $this->actingAs($medico);

            Livewire::test(ViewMedicalConsultation::class, ['record' => $consultation->getKey()])->assertOk();
            Livewire::test(ViewMedicalConsultation::class, ['record' => $consultation->getKey()])->assertOk();

            $this->assertSame(
                1,
                $this->readEvents('medical_consultations', (int) $consultation->getKey()),
            );
        });
    }

    public function test_la_lectura_en_la_propia_sede_no_genera_eventos(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $medico = $this->medicoDeNorte();
            ['patient' => $patient] = $this->pacienteEn($sedes['norte']);

            $this->actingAs($medico);

            Livewire::test(ViewPatient::class, ['record' => $patient->getKey()])->assertOk();

            $this->assertSame(0, $this->readEvents('patients', (int) $patient->getKey()));
        });
    }

    public function test_el_superadministrador_no_genera_ruido(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            ['patient' => $patient] = $this->pacienteEn($sedes['central']);

            /** @var User $admin */
            $admin = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();
            $admin->syncRoles(['super_admin']);
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            $this->actingAs($admin->refresh());

            Livewire::test(ViewPatient::class, ['record' => $patient->getKey()])->assertOk();

            $this->assertSame(0, $this->readEvents('patients', (int) $patient->getKey()));
        });
    }
}
