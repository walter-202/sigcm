<?php

declare(strict_types=1);

namespace Tests\Feature\Agenda;

use App\Actions\Appointments\CancelarCita;
use App\Actions\Appointments\CorregirEstadoCita;
use App\Actions\Appointments\MarcarNoAsistio;
use App\Actions\Appointments\ReprogramarCitaVencida;
use App\Actions\Clinical\ProgramarCitaDeControl;
use App\Data\Appointments\ReprogramarCitaData;
use App\Enums\AppointmentStatus;
use App\Enums\FollowUpStatus;
use App\Exceptions\Domain\TransicionNoPermitida;
use App\Filament\Resources\ClinicalRecords\Pages\ViewClinicalRecord;
use App\Filament\Resources\ClinicalRecords\RelationManagers\ClinicalFollowUpPlansRelationManager;
use App\Filament\Resources\MedicalConsultations\Pages\ViewMedicalConsultation;
use App\Filament\Resources\MedicalConsultations\RelationManagers\OriginatedFollowUpPlansRelationManager;
use App\Models\Appointment;
use App\Models\ClinicalRecord;
use App\Models\Doctor;
use App\Models\FollowUpPlan;
use App\Models\Site;
use App\Models\User;
use App\Support\Sites\CurrentSite;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Agenda\Concerns\CleansClinicSchedule;
use Tests\TestCase;

final class SeguimientoDeControlTest extends TestCase
{
    use CleansClinicSchedule;

    private function scenario(callable $test): void
    {
        config(['database.default' => 'pgsql']);
        $db = DB::connection('pgsql');
        $db->beginTransaction();
        try {
            $this->travelTo(now()->setDate(2030, 1, 7)->setTime(8, 0));
            $this->resetClinicSchedule();
            Filament::setCurrentPanel('admin');
            $site = Site::query()->orderBy('id')->firstOrFail();
            $user = User::query()->where('email', 'medico@sigcm.local')->firstOrFail();
            $doctor = $user->doctor ?? Doctor::query()->orderBy('id')->firstOrFail();
            $doctor->update(['user_id' => $user->id]);
            $doctor->sites()->syncWithoutDetaching([$site->id]);
            $user->sites()->sync([$site->id]);
            $this->actingAs($user);
            app(CurrentSite::class)->set($site->id);
            $record = ClinicalRecord::query()->orderBy('id')->firstOrFail();
            $plan = FollowUpPlan::query()->whereHas('originatingConsultation', fn ($query) => $query->where('patient_id', $record->patient_id))
                ->where('status', 'pending')->whereNull('appointment_id')->firstOrFail();
            $stale = $plan->fresh();
            $appointment = app(ProgramarCitaDeControl::class)->handle(
                $plan, $record->patient_id, $doctor->id, $user->id, '2030-01-07 10:00', '2030-01-07 10:30',
            );
            $test($plan->refresh(), $appointment, $record, $stale);
        } finally {
            $db->rollBack();
            $this->travelBack();
        }
    }

    public function test_dos_formularios_del_mismo_plan_no_generan_dos_reservas_en_franjas_distintas(): void
    {
        $this->scenario(function (FollowUpPlan $plan, Appointment $appointment, ClinicalRecord $record, FollowUpPlan $stale): void {
            try {
                app(ProgramarCitaDeControl::class)->handle($stale, $record->patient_id, $appointment->doctor_id, auth()->id(), '2030-01-07 11:00', '2030-01-07 11:30');
                self::fail('La segunda solicitud debía rechazarse.');
            } catch (TransicionNoPermitida $e) {
                self::assertSame(__('dominio.follow_up_changed'), $e->getMessage());
            }
            self::assertSame($appointment->id, $plan->fresh()->appointment_id);
            self::assertSame(1, Appointment::query()->where('patient_id', $record->patient_id)->whereDate('starts_at', '2030-01-07')->count());
        });
    }

    public function test_cancelar_un_control_permite_reservarlo_de_nuevo_y_preserva_el_enlace_en_auditoria(): void
    {
        $this->scenario(function (FollowUpPlan $plan, Appointment $appointment, ClinicalRecord $record): void {
            app(CancelarCita::class)->handle($appointment, auth()->id(), 'Cambio de horario');
            self::assertSame(FollowUpStatus::Pending, $plan->refresh()->status);
            self::assertSame($appointment->id, $plan->appointment_id);
            Livewire::test(ClinicalFollowUpPlansRelationManager::class, ['ownerRecord' => $record, 'pageClass' => ViewClinicalRecord::class])
                ->assertTableActionHidden('atenderControl', $plan)
                ->callTableAction('programarCitaControl', $plan, data: [
                    'doctor_id' => $appointment->doctor_id, 'starts_at' => '2030-01-07 11:00', 'ends_at' => '2030-01-07 11:30',
                ])->assertNotified(__('sigcm.ui.notifications.follow_up_scheduled'));
            self::assertSame(FollowUpStatus::Scheduled, $plan->refresh()->status);
            self::assertNotSame($appointment->id, $plan->appointment_id);
            self::assertSame(AppointmentStatus::Cancelled, $appointment->fresh()->status);
            self::assertTrue(DB::table('audit_events')->where('entity_name', 'follow_up_plans')->where('entity_id', $plan->id)
                ->where('actor_user_id', auth()->id())->where('changed_fields->previous->appointment_id', $appointment->id)
                ->where('changed_fields->new->appointment_id', $plan->appointment_id)->exists());
        });
    }

    public function test_inasistencia_conserva_cita_y_una_correccion_restablece_el_control(): void
    {
        $this->scenario(function (FollowUpPlan $plan, Appointment $appointment, ClinicalRecord $record): void {
            app(MarcarNoAsistio::class)->handle($appointment, auth()->id());
            self::assertSame(FollowUpStatus::Missed, $plan->refresh()->status);
            Livewire::test(ClinicalFollowUpPlansRelationManager::class, ['ownerRecord' => $record, 'pageClass' => ViewClinicalRecord::class])
                ->assertTableActionHidden('atenderControl', $plan)->assertTableActionVisible('programarCitaControl', $plan);
            Livewire::test(OriginatedFollowUpPlansRelationManager::class, ['ownerRecord' => $plan->originatingConsultation, 'pageClass' => ViewMedicalConsultation::class])
                ->assertTableActionVisible('programarCitaControl', $plan);
            app(CorregirEstadoCita::class)->handle($appointment, auth()->id(), AppointmentStatus::Confirmed, 'Corrección administrativa');
            self::assertSame(FollowUpStatus::Scheduled, $plan->refresh()->status);
            self::assertSame($appointment->id, $plan->appointment_id);
            Livewire::test(ClinicalFollowUpPlansRelationManager::class, ['ownerRecord' => $record, 'pageClass' => ViewClinicalRecord::class])
                ->assertTableActionVisible('atenderControl', $plan)->assertTableActionHidden('programarCitaControl', $plan);
        });
    }

    public function test_reintento_desde_consulta_de_origen_tras_inasistencia_no_borra_la_cita_anterior(): void
    {
        $this->scenario(function (FollowUpPlan $plan, Appointment $appointment): void {
            $this->travelTo(now()->setTime(11, 0));
            app(MarcarNoAsistio::class)->handle($appointment, auth()->id());

            Livewire::test(OriginatedFollowUpPlansRelationManager::class, [
                'ownerRecord' => $plan->originatingConsultation, 'pageClass' => ViewMedicalConsultation::class,
            ])->callTableAction('programarCitaControl', $plan, data: [
                'doctor_id' => $appointment->doctor_id, 'starts_at' => '2030-01-07 15:00', 'ends_at' => '2030-01-07 15:30',
            ])->assertNotified(__('sigcm.ui.notifications.follow_up_scheduled'));

            self::assertSame(AppointmentStatus::NoShow, $appointment->fresh()->status);
            self::assertSame(FollowUpStatus::Scheduled, $plan->refresh()->status);
            self::assertSame(AppointmentStatus::Confirmed, $plan->appointment->status);
            self::assertSame($appointment->patient_id, $plan->appointment->patient_id);
        });
    }

    public function test_no_permite_trasladar_un_plan_a_otro_paciente_al_reintentar(): void
    {
        $this->scenario(function (FollowUpPlan $plan, Appointment $appointment): void {
            app(CancelarCita::class)->handle($appointment, auth()->id(), 'Cambio de horario');
            $other = ClinicalRecord::query()->where('patient_id', '!=', $appointment->patient_id)->firstOrFail();

            try {
                app(ProgramarCitaDeControl::class)->handle($plan->refresh(), $other->patient_id, $appointment->doctor_id, auth()->id(), '2030-01-07 11:00', '2030-01-07 11:30');
                self::fail('No debe sustituirse al paciente de origen.');
            } catch (TransicionNoPermitida $exception) {
                self::assertSame(__('dominio.follow_up_changed'), $exception->getMessage());
            }
            self::assertSame(FollowUpStatus::Pending, $plan->refresh()->status);
            self::assertSame($appointment->id, $plan->appointment_id);
        });
    }

    public function test_vencimiento_no_es_inasistencia_y_se_reprograma_la_misma_cita(): void
    {
        $this->scenario(function (FollowUpPlan $plan, Appointment $appointment, ClinicalRecord $record): void {
            $this->travelTo(now()->setTime(12, 0));
            $component = ['ownerRecord' => $record, 'pageClass' => ViewClinicalRecord::class];
            Livewire::test(ClinicalFollowUpPlansRelationManager::class, $component)->assertTableActionHidden('atenderControl', $plan);
            $this->artisan('sigcm:cerrar-citas-vencidas')->assertSuccessful();
            self::assertSame(AppointmentStatus::Expired, $appointment->refresh()->status);
            Livewire::test(ClinicalFollowUpPlansRelationManager::class, $component)
                ->assertTableActionHidden('atenderControl', $plan)->assertTableActionHidden('programarCitaControl', $plan);
            app(ReprogramarCitaVencida::class)->handle($appointment, auth()->id(), new ReprogramarCitaData(
                '2030-01-07 15:00', '2030-01-07 15:30', 'Nueva hora',
            ));
            self::assertSame(FollowUpStatus::Scheduled, $plan->refresh()->status);
            self::assertSame($appointment->id, $plan->appointment_id);
            Livewire::test(ClinicalFollowUpPlansRelationManager::class, $component)->assertTableActionVisible('atenderControl', $plan);
        });
    }
}
