<?php

declare(strict_types=1);

namespace Tests\Feature\Arquitectura\Acciones;

use App\Actions\Appointments\CancelarCita;
use App\Actions\Appointments\ConfirmarCita;
use App\Actions\Appointments\CorregirEstadoCita;
use App\Actions\Appointments\MarcarNoAsistio;
use App\Actions\Appointments\RegistrarLlegada;
use App\Actions\Appointments\ReprogramarCita;
use App\Actions\Appointments\ReservarCita;
use App\Data\Appointments\ReprogramarCitaData;
use App\Data\Appointments\ReservarCitaData;
use App\Enums\AppointmentStatus;
use App\Exceptions\Domain\CitaSolapada;
use App\Exceptions\Domain\EstadoNoAgendable;
use App\Exceptions\Domain\IntegridadDeDatos;
use App\Exceptions\Domain\TransicionNoPermitida;
use App\Filament\Resources\Appointments\Pages\ViewAppointment;
use App\Filament\Widgets\AgendaCalendarWidget;
use App\Models\Appointment;
use App\Models\AppointmentReschedule;
use App\Models\AuditEvent;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Site;
use App\Models\User;
use App\Support\Appointments\Contracts\ClinicHoursProvider;
use App\Support\Sites\CurrentSite;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * #54 PR 1: Actions de citas. Cada Action se prueba con caso feliz, transición
 * no permitida y —a nivel de pantalla— el actor sin permiso.
 */
class ActionsDeCitasTest extends TestCase
{
    private User $recepcion;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');

        Carbon::setTestNow(Carbon::parse('2026-12-02 08:00:00', 'America/La_Paz'));

        $this->recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();

        // Horario por defecto del centro (lun–sáb 07:00–20:00).
        DB::table('clinic_settings')->where('key', 'clinic.schedule')->delete();
        app()->forgetInstance(ClinicHoursProvider::class);

        // Multisede (#36): se opera en la sede inicial.
        app(CurrentSite::class)->set(
            (int) Site::query()->orderBy('id')->value('id')
        );
    }

    protected function tearDown(): void
    {
        app(CurrentSite::class)->set(null);
        Carbon::setTestNow();
        DB::purge('pgsql');

        parent::tearDown();
    }

    /**
     * @param  callable(): void  $callback
     */
    private function inRollback(callable $callback): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $callback();
        } finally {
            $connection->rollBack();
        }
    }

    private function newAppointment(AppointmentStatus $status = AppointmentStatus::Pending): Appointment
    {
        return Appointment::factory()->create([
            'patient_id' => Patient::factory(),
            'doctor_id' => Doctor::factory(),
            'starts_at' => '2026-12-04 09:00:00-04',
            'ends_at' => '2026-12-04 09:30:00-04',
            'status' => $status,
        ]);
    }

    public function test_reservar_cita_crea_una_cita_pendiente(): void
    {
        $this->inRollback(function (): void {
            $patient = Patient::factory()->create();
            $doctor = Doctor::factory()->create();

            $appointment = app(ReservarCita::class)->handle(new ReservarCitaData(
                patientId: $patient->id,
                doctorId: $doctor->id,
                startsAt: '2026-12-04 10:00:00',
                endsAt: '2026-12-04 10:30:00',
                createdByUserId: $this->recepcion->id,
                reason: 'Control de seguimiento',
            ));

            expect($appointment->currentStatus())->toBe(AppointmentStatus::Pending)
                ->and($appointment->patientIdentifier())->toBe($patient->id)
                ->and($appointment->fresh())->not->toBeNull();
        });
    }

    public function test_reservar_cita_rechaza_el_solape_del_mismo_medico(): void
    {
        $this->inRollback(function (): void {
            $doctor = Doctor::factory()->create();
            $patient = Patient::factory()->create();
            $otroPaciente = Patient::factory()->create();

            app(ReservarCita::class)->handle(new ReservarCitaData(
                patientId: $patient->id,
                doctorId: $doctor->id,
                startsAt: '2026-12-04 11:00:00',
                endsAt: '2026-12-04 11:30:00',
            ));

            expect(fn () => app(ReservarCita::class)->handle(new ReservarCitaData(
                patientId: $otroPaciente->id,
                doctorId: $doctor->id,
                startsAt: '2026-12-04 11:15:00',
                endsAt: '2026-12-04 11:45:00',
            )))->toThrow(CitaSolapada::class);

            expect(Appointment::query()->where('doctor_id', $doctor->id)->count())->toBe(1);
        });
    }

    public function test_reservar_cita_respeta_el_estado_confirmado(): void
    {
        $this->inRollback(function (): void {
            $patient = Patient::factory()->create();
            $doctor = Doctor::factory()->create();

            $appointment = app(ReservarCita::class)->handle(new ReservarCitaData(
                patientId: $patient->id,
                doctorId: $doctor->id,
                startsAt: '2026-12-04 12:00:00',
                endsAt: '2026-12-04 12:30:00',
                status: AppointmentStatus::Confirmed,
            ));

            // Regresión: el calendario elegía «Confirmada» y quedaba en pending.
            expect($appointment->currentStatus())->toBe(AppointmentStatus::Confirmed);
        });
    }

    public function test_reservar_cita_rechaza_un_estado_no_agendable(): void
    {
        $this->inRollback(function (): void {
            $patient = Patient::factory()->create();
            $doctor = Doctor::factory()->create();

            expect(fn () => app(ReservarCita::class)->handle(new ReservarCitaData(
                patientId: $patient->id,
                doctorId: $doctor->id,
                startsAt: '2026-12-04 12:00:00',
                endsAt: '2026-12-04 12:30:00',
                status: AppointmentStatus::Completed,
            )))->toThrow(EstadoNoAgendable::class);

            expect(Appointment::query()->where('patient_id', $patient->id)->count())->toBe(0);
        });
    }

    public function test_confirmar_cita_transiciona_desde_pendiente(): void
    {
        $this->inRollback(function (): void {
            $appointment = $this->newAppointment();

            $confirmed = app(ConfirmarCita::class)->handle($appointment, $this->recepcion->id);

            expect($confirmed->currentStatus())->toBe(AppointmentStatus::Confirmed);
        });
    }

    public function test_confirmar_cita_rechaza_una_transicion_no_permitida(): void
    {
        $this->inRollback(function (): void {
            $appointment = $this->newAppointment(AppointmentStatus::Completed);

            expect(fn () => app(ConfirmarCita::class)->handle($appointment, $this->recepcion->id))
                ->toThrow(TransicionNoPermitida::class);

            expect($appointment->fresh()?->currentStatus())->toBe(AppointmentStatus::Completed);
        });
    }

    public function test_registrar_llegada_y_marcar_no_asistio(): void
    {
        $this->inRollback(function (): void {
            $pending = $this->newAppointment(AppointmentStatus::Confirmed);

            $checkedIn = app(RegistrarLlegada::class)->handle($pending, $this->recepcion->id);
            expect($checkedIn->currentStatus())->toBe(AppointmentStatus::CheckedIn);

            $otra = $this->newAppointment(AppointmentStatus::Pending);
            $noShow = app(MarcarNoAsistio::class)->handle($otra, $this->recepcion->id);
            expect($noShow->currentStatus())->toBe(AppointmentStatus::NoShow);
        });
    }

    public function test_marcar_no_asistio_rechaza_una_cita_ya_completada(): void
    {
        $this->inRollback(function (): void {
            $completed = $this->newAppointment(AppointmentStatus::Completed);

            expect(fn () => app(MarcarNoAsistio::class)->handle($completed, $this->recepcion->id))
                ->toThrow(TransicionNoPermitida::class);
        });
    }

    public function test_cancelar_cita_guarda_el_motivo_y_lo_audita(): void
    {
        $this->inRollback(function (): void {
            $appointment = $this->newAppointment();

            $cancelled = app(CancelarCita::class)->handle($appointment, $this->recepcion->id, 'El paciente avisó');

            expect($cancelled->currentStatus())->toBe(AppointmentStatus::Cancelled)
                ->and($cancelled->cancellationReason())->toBe('El paciente avisó');

            $audit = AuditEvent::query()
                ->where('entity_name', 'appointments')
                ->where('entity_id', $appointment->id)
                ->get()
                ->first(fn ($event): bool => ($event->changed_fields['reason'] ?? null) === 'El paciente avisó');

            expect($audit)->not->toBeNull();
        });
    }

    public function test_cancelar_cita_exige_motivo(): void
    {
        $this->inRollback(function (): void {
            $appointment = $this->newAppointment();

            expect(fn () => app(CancelarCita::class)->handle($appointment, $this->recepcion->id, '   '))
                ->toThrow(\InvalidArgumentException::class);
        });
    }

    public function test_reprogramar_cita_deja_historial(): void
    {
        $this->inRollback(function (): void {
            $appointment = $this->newAppointment(AppointmentStatus::Confirmed);

            app(ReprogramarCita::class)->handle(
                appointment: $appointment,
                actorUserId: $this->recepcion->id,
                data: new ReprogramarCitaData(
                    newStart: '2026-12-04 15:00:00',
                    newEnd: '2026-12-04 15:30:00',
                    reason: 'Cambio pedido por el paciente',
                ),
            );

            $appointment->refresh();
            expect($appointment->startMoment()->format('H:i'))->toBe('15:00');

            $reschedule = AppointmentReschedule::query()->where('appointment_id', $appointment->id)->sole();
            expect($reschedule->reason)->toBe('Cambio pedido por el paciente')
                ->and($reschedule->changed_by_user_id)->toBe($this->recepcion->id);
        });
    }

    public function test_reprogramar_cita_rechaza_una_cita_terminal(): void
    {
        $this->inRollback(function (): void {
            $appointment = $this->newAppointment(AppointmentStatus::Completed);

            expect(fn () => app(ReprogramarCita::class)->handle(
                appointment: $appointment,
                actorUserId: $this->recepcion->id,
                data: new ReprogramarCitaData(
                    newStart: '2026-12-04 16:00:00',
                    newEnd: '2026-12-04 16:30:00',
                    reason: 'Intento inválido',
                ),
            ))->toThrow(IntegridadDeDatos::class, 'No se puede reprogramar una cita en estado completed.');

            expect($appointment->fresh()?->currentStatus())->toBe(AppointmentStatus::Completed);
        });
    }

    public function test_corregir_estado_de_una_cita_vencida(): void
    {
        $this->inRollback(function (): void {
            $appointment = $this->newAppointment(AppointmentStatus::Expired);

            $corrected = app(CorregirEstadoCita::class)->handle(
                appointment: $appointment,
                actorUserId: $this->recepcion->id,
                targetStatus: AppointmentStatus::Confirmed,
                reason: 'Sí se atendió, se registró tarde',
            );

            expect($corrected->currentStatus())->toBe(AppointmentStatus::Confirmed);
        });
    }

    public function test_el_modal_del_calendario_crea_la_cita_confirmada(): void
    {
        $this->inRollback(function (): void {
            $patient = Patient::factory()->create();
            $doctor = Doctor::factory()->create();
            $this->actingAs($this->recepcion);

            Livewire::test(AgendaCalendarWidget::class)
                ->callAction('createAppointment', data: [
                    'patient_id' => $patient->id,
                    'doctor_id' => $doctor->id,
                    'starts_at' => '2026-12-04 17:00:00',
                    'ends_at' => '2026-12-04 17:30:00',
                    'status' => AppointmentStatus::Confirmed->value,
                    'reason' => 'Cita confirmada desde el calendario',
                ])
                ->assertNotified(__('sigcm.schedule.created_ok'));

            $created = Appointment::query()->where('reason', 'Cita confirmada desde el calendario')->sole();

            expect($created->currentStatus())->toBe(AppointmentStatus::Confirmed);
        });
    }

    public function test_un_actor_sin_permiso_no_cancela_desde_la_pantalla(): void
    {
        $this->inRollback(function (): void {
            $appointment = $this->newAppointment();

            $sinPermiso = User::factory()->create(['is_active' => true]);
            $sinPermiso->givePermissionTo(['ViewAny:Appointment', 'View:Appointment']);
            $sinPermiso->sites()->sync([$appointment->siteIdentifier()]);
            $this->actingAs($sinPermiso);

            Livewire::test(ViewAppointment::class, [
                'record' => $appointment->getRouteKey(),
            ])
                ->assertActionHidden('cancelarCita')
                ->assertActionHidden('reprogramar');

            expect($appointment->fresh()?->currentStatus())->toBe(AppointmentStatus::Pending);
        });
    }
}
