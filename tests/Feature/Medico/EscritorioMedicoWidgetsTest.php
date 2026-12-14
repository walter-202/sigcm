<?php

declare(strict_types=1);

namespace Tests\Feature\Medico;

use App\Enums\AppointmentStatus;
use App\Enums\ConsultationStatus;
use App\Filament\Widgets\BorradoresPendientesWidget;
use App\Filament\Widgets\CitasVencidasMedicoWidget;
use App\Filament\Widgets\MedicoHoyWidget;
use App\Models\Appointment;
use App\Models\AuditEvent;
use App\Models\Doctor;
use App\Models\MedicalConsultation;
use App\Models\Patient;
use App\Models\Site;
use App\Models\User;
use App\Support\Sites\ClinicTimezone;
use App\Support\Sites\CurrentSite;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class EscritorioMedicoWidgetsTest extends TestCase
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
     * @return array{User, Doctor, Site}
     */
    private function medicoConPerfil(): array
    {
        /** @var User $medico */
        $medico = User::query()->where('email', 'medico@sigcm.local')->firstOrFail();
        $medico->syncRoles(['medico']);

        $doctor = $medico->doctor ?? Doctor::query()->orderBy('id')->firstOrFail();
        if ((int) $doctor->user_id !== (int) $medico->id) {
            $doctor->update(['user_id' => $medico->id]);
            $doctor->refresh();
        }

        $site = $doctor->sites()->orderBy('sites.id')->first() ?? Site::query()->orderBy('id')->firstOrFail();
        $doctor->sites()->syncWithoutDetaching([$site->id]);
        $medico->sites()->syncWithoutDetaching([$site->id]);
        app(CurrentSite::class)->set($site->id);

        return [$medico->refresh(), $doctor, $site];
    }

    private function nextBusinessDay(): CarbonImmutable
    {
        $day = app(ClinicTimezone::class)->now()->addDays(2)->startOfDay();

        while ($day->isSunday()) {
            $day = $day->addDay();
        }

        return $day;
    }

    public function test_widgets_solo_son_visibles_para_rol_medico_vinculado(): void
    {
        $this->enTransaccion(function (): void {
            [$medico] = $this->medicoConPerfil();
            $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $admin = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();

            $this->actingAs($medico);
            $this->assertTrue(MedicoHoyWidget::canView());
            $this->assertTrue(BorradoresPendientesWidget::canView());
            $this->assertTrue(CitasVencidasMedicoWidget::canView());

            foreach ([$recepcion, $admin] as $otherUser) {
                $this->flushSession();
                $this->actingAs($otherUser);
                $this->assertFalse(MedicoHoyWidget::canView());
                $this->assertFalse(BorradoresPendientesWidget::canView());
                $this->assertFalse(CitasVencidasMedicoWidget::canView());
            }
        });
    }

    public function test_medico_hoy_ordena_en_sala_confirmadas_y_pendientes_y_aisla_por_medico(): void
    {
        $this->enTransaccion(function (): void {
            [$medico, $doctor, $site] = $this->medicoConPerfil();
            $otherDoctor = Doctor::query()->whereKeyNot($doctor->id)->firstOrFail();
            $otherDoctor->sites()->syncWithoutDetaching([$site->id]);
            $patient = Patient::query()->orderBy('id')->firstOrFail();

            $localNow = app(ClinicTimezone::class)->now();
            $dayStart = $localNow->startOfDay()->setTimezone('UTC');
            $dayEnd = $localNow->endOfDay()->setTimezone('UTC');

            DB::table('appointments')
                ->where('doctor_id', $doctor->id)
                ->whereBetween('starts_at', [$dayStart, $dayEnd])
                ->whereIn('status', AppointmentStatus::activeValues())
                ->update([
                    'status' => AppointmentStatus::Cancelled->value,
                    'cancellation_reason' => 'Aislamiento de prueba',
                ]);

            $anchor = $localNow->hour < 1
                ? $localNow->addMinutes(10)
                : $localNow->subMinutes(35);

            $pending = Appointment::factory()->create([
                'patient_id' => $patient->id,
                'doctor_id' => $doctor->id,
                'site_id' => $site->id,
                'starts_at' => $anchor->addMinutes(45)->setTimezone('UTC'),
                'ends_at' => $anchor->addMinutes(60)->setTimezone('UTC'),
                'status' => AppointmentStatus::Pending,
                'reason' => 'Cita pendiente de hoy',
            ]);

            $confirmed = Appointment::factory()->create([
                'patient_id' => $patient->id,
                'doctor_id' => $doctor->id,
                'site_id' => $site->id,
                'starts_at' => $anchor->addMinutes(30)->setTimezone('UTC'),
                'ends_at' => $anchor->addMinutes(45)->setTimezone('UTC'),
                'status' => AppointmentStatus::Confirmed,
                'reason' => 'Cita confirmada de hoy',
            ]);

            $checkedInRecent = Appointment::factory()->create([
                'patient_id' => $patient->id,
                'doctor_id' => $doctor->id,
                'site_id' => $site->id,
                'starts_at' => $anchor->addMinutes(15)->setTimezone('UTC'),
                'ends_at' => $anchor->addMinutes(30)->setTimezone('UTC'),
                'status' => AppointmentStatus::CheckedIn,
                'reason' => 'En sala recién llegado',
            ]);
            DB::table('appointments')->where('id', $checkedInRecent->id)->update(['updated_at' => now()->subMinutes(4)]);

            $checkedInOldest = Appointment::factory()->create([
                'patient_id' => $patient->id,
                'doctor_id' => $doctor->id,
                'site_id' => $site->id,
                'starts_at' => $anchor->setTimezone('UTC'),
                'ends_at' => $anchor->addMinutes(15)->setTimezone('UTC'),
                'status' => AppointmentStatus::CheckedIn,
                'reason' => 'En sala con mayor espera',
            ]);
            DB::table('appointments')->where('id', $checkedInOldest->id)->update(['updated_at' => now()->subMinutes(16)]);

            $otherPatient = Patient::query()->whereKeyNot($patient->id)->firstOrFail();

            $foreign = Appointment::factory()->create([
                'patient_id' => $otherPatient->id,
                'doctor_id' => $otherDoctor->id,
                'site_id' => $site->id,
                'starts_at' => $anchor->setTimezone('UTC'),
                'ends_at' => $anchor->addMinutes(15)->setTimezone('UTC'),
                'status' => AppointmentStatus::CheckedIn,
                'reason' => 'Cita de otro médico hoy',
            ]);

            $this->actingAs($medico);

            Livewire::test(MedicoHoyWidget::class)
                ->assertOk()
                ->assertCanSeeTableRecords([
                    $checkedInOldest,
                    $checkedInRecent,
                    $confirmed,
                    $pending,
                ], inOrder: true)
                ->assertCanNotSeeTableRecords([$foreign])
                ->assertSee('16 min')
                ->assertTableActionVisible('atenderConsulta', $checkedInOldest);
        });
    }

    public function test_borradores_pendientes_solo_muestra_borradores_del_medico(): void
    {
        $this->enTransaccion(function (): void {
            [$medico, $doctor] = $this->medicoConPerfil();
            $otherDoctor = Doctor::query()->whereKeyNot($doctor->id)->firstOrFail();
            $patient = Patient::query()->orderBy('id')->firstOrFail();

            $ownDraft = MedicalConsultation::factory()->create([
                'patient_id' => $patient->id,
                'doctor_id' => $doctor->id,
                'status' => ConsultationStatus::Draft,
                'chief_complaint' => 'Borrador propio sin firmar',
            ]);

            $ownSigned = MedicalConsultation::factory()->create([
                'patient_id' => $patient->id,
                'doctor_id' => $doctor->id,
                'status' => ConsultationStatus::Signed,
                'chief_complaint' => 'Consulta ya firmada',
                'signed_at' => now(),
            ]);

            $foreignDraft = MedicalConsultation::factory()->create([
                'patient_id' => $patient->id,
                'doctor_id' => $otherDoctor->id,
                'status' => ConsultationStatus::Draft,
                'chief_complaint' => 'Borrador de otro médico',
            ]);

            $this->actingAs($medico);

            Livewire::test(BorradoresPendientesWidget::class)
                ->assertOk()
                ->assertCanSeeTableRecords([$ownDraft])
                ->assertCanNotSeeTableRecords([$ownSigned, $foreignDraft]);
        });
    }

    public function test_citas_vencidas_permite_no_asistio_reprogramar_y_completar_con_consulta(): void
    {
        $this->enTransaccion(function (): void {
            [$medico, $doctor, $site] = $this->medicoConPerfil();
            $otherDoctor = Doctor::query()->whereKeyNot($doctor->id)->firstOrFail();
            $otherDoctor->sites()->syncWithoutDetaching([$site->id]);
            $patient = Patient::query()->orderBy('id')->firstOrFail();

            $basePast = now()->subDays(2);

            $expiredNoShow = Appointment::factory()->create([
                'patient_id' => $patient->id,
                'doctor_id' => $doctor->id,
                'site_id' => $site->id,
                'starts_at' => $basePast->copy()->setTime(8, 0),
                'ends_at' => $basePast->copy()->setTime(8, 30),
                'status' => AppointmentStatus::Expired,
                'reason' => 'Vencida para marcar inasistencia',
            ]);

            $expiredReschedule = Appointment::factory()->create([
                'patient_id' => $patient->id,
                'doctor_id' => $doctor->id,
                'site_id' => $site->id,
                'starts_at' => $basePast->copy()->setTime(9, 0),
                'ends_at' => $basePast->copy()->setTime(9, 30),
                'status' => AppointmentStatus::Expired,
                'reason' => 'Vencida para reprogramar',
            ]);

            $expiredAttend = Appointment::factory()->create([
                'patient_id' => $patient->id,
                'doctor_id' => $doctor->id,
                'site_id' => $site->id,
                'starts_at' => $basePast->copy()->setTime(10, 0),
                'ends_at' => $basePast->copy()->setTime(10, 30),
                'status' => AppointmentStatus::Expired,
                'reason' => 'Vencida atendida tarde',
            ]);

            $foreignExpired = Appointment::factory()->create([
                'patient_id' => $patient->id,
                'doctor_id' => $otherDoctor->id,
                'site_id' => $site->id,
                'starts_at' => $basePast->copy()->setTime(11, 0),
                'ends_at' => $basePast->copy()->setTime(11, 30),
                'status' => AppointmentStatus::Expired,
                'reason' => 'Vencida de otro médico',
            ]);

            $this->actingAs($medico);

            $widget = Livewire::test(CitasVencidasMedicoWidget::class)
                ->assertOk()
                ->assertCanSeeTableRecords([$expiredNoShow, $expiredReschedule, $expiredAttend])
                ->assertCanNotSeeTableRecords([$foreignExpired]);

            $widget->callTableAction('marcarNoAsistio', $expiredNoShow, data: [
                'reason' => 'Paciente confirmó inasistencia telefónica.',
            ])
                ->assertHasNoTableActionErrors()
                ->assertNotified(__('sigcm.schedule.no_show_ok'));

            $this->assertSame(AppointmentStatus::NoShow, $expiredNoShow->fresh()?->status);
            $this->assertTrue(AuditEvent::query()
                ->where('entity_name', 'appointments')
                ->where('entity_id', $expiredNoShow->id)
                ->exists());

            $futureDay = $this->nextBusinessDay();

            $widget->callTableAction('reprogramarVencida', $expiredReschedule, data: [
                'new_start' => $futureDay->setTime(10, 0)->format('Y-m-d H:i:s'),
                'new_end' => $futureDay->setTime(10, 30)->format('Y-m-d H:i:s'),
                'reason' => 'Reagendada por solicitud del paciente.',
            ])
                ->assertHasNoTableActionErrors()
                ->assertNotified(__('sigcm.schedule.rescheduled_ok'));

            $this->assertSame(AppointmentStatus::Confirmed, $expiredReschedule->fresh()?->status);
            $this->assertDatabaseHas('appointment_reschedules', [
                'appointment_id' => $expiredReschedule->id,
                'reason' => 'Reagendada por solicitud del paciente.',
            ]);

            $widget->callTableAction('completarConConsulta', $expiredAttend, data: [
                'reason' => 'Paciente fue atendido y se registra su nota.',
            ])
                ->assertHasNoTableActionErrors()
                ->assertRedirect(route('filament.admin.resources.medical-consultations.create', [
                    'appointment_id' => $expiredAttend->id,
                ]));

            $this->assertSame(AppointmentStatus::CheckedIn, $expiredAttend->fresh()?->status);
        });
    }
}
