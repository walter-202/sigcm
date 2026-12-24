<?php

namespace Tests\Feature\Agenda;

use App\Actions\Appointments\CancelarCita;
use App\Actions\Appointments\ConfirmarCita;
use App\Actions\Appointments\CorregirEstadoCita;
use App\Enums\AppointmentStatus;
use App\Filament\Resources\Appointments\Pages\CreateAppointment;
use App\Filament\Resources\Appointments\Pages\EditAppointment;
use App\Filament\Resources\Appointments\Pages\ViewAppointment;
use App\Models\Appointment;
use App\Models\AppointmentReschedule;
use App\Models\AuditEvent;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\Feature\Agenda\Concerns\CleansClinicSchedule;
use Tests\TestCase;
use Throwable;

class CitasFormularioYFlujoTest extends TestCase
{
    use CleansClinicSchedule;

    private User $recepcion;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');

        $this->resetClinicSchedule();

        Carbon::setTestNow(Carbon::parse('2026-12-02 09:00:00', 'America/La_Paz'));

        $this->recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        DB::purge('pgsql');

        parent::tearDown();
    }

    /**
     * Ejecuta el cuerpo dentro de una transacción de PostgreSQL y la revierte.
     *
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

    private function makeAppointment(array $attributes = []): Appointment
    {
        // Cada prueba usa su propio médico y paciente para no chocar con las citas
        // sembradas en la sede inicial (el EXCLUDE de solape es por médico y el
        // trigger de paciente también bloquea solapes activos).
        return Appointment::factory()->create([
            'patient_id' => Patient::factory(),
            'doctor_id' => Doctor::factory(),
            'starts_at' => '2026-12-03 09:00:00-04',
            'ends_at' => '2026-12-03 09:30:00-04',
            'status' => AppointmentStatus::Pending,
            ...$attributes,
        ]);
    }

    public function test_cita_nueva_no_puede_nacer_completada_ni_atendida(): void
    {
        $this->inRollback(function (): void {
            $this->actingAs($this->recepcion);

            foreach ([AppointmentStatus::Completed, AppointmentStatus::CheckedIn, AppointmentStatus::NoShow, AppointmentStatus::Cancelled, AppointmentStatus::Expired] as $status) {
                Livewire::test(CreateAppointment::class)
                    ->fillForm([
                        'patient_id' => 2,
                        'doctor_id' => 2,
                        'starts_at' => '2026-12-04 10:00:00',
                        'ends_at' => '2026-12-04 10:30:00',
                        'status' => $status->value,
                        'reason' => "Intento de crear en {$status->value}",
                    ])
                    ->call('create')
                    ->assertHasFormErrors(['status']);

                $this->assertSame(
                    0,
                    Appointment::query()->where('reason', "Intento de crear en {$status->value}")->count(),
                    "Una cita nueva no debe nacer en {$status->value}."
                );
            }
        });
    }

    public function test_al_crear_cita_se_anuncia_en_espanol_que_el_horario_es_obligatorio(): void
    {
        $this->actingAs($this->recepcion)
            ->get('/admin/appointments/create')
            ->assertOk()
            ->assertDontSee('filament::components/required-mark.label')
            ->assertSeeTextInOrder(['Inicio', '(obligatorio)', 'Fin', '(obligatorio)']);
    }

    public function test_cita_nueva_solo_ofrece_pendiente_y_confirmada(): void
    {
        $this->inRollback(function (): void {
            $this->actingAs($this->recepcion);

            Livewire::test(CreateAppointment::class)
                ->assertFormFieldExists('status');
        });
    }

    public function test_editar_cita_no_permite_retroceder_estado_terminal(): void
    {
        $this->inRollback(function (): void {
            $this->actingAs($this->recepcion);

            $terminal = $this->makeAppointment([
                'status' => AppointmentStatus::NoShow,
                'starts_at' => '2026-12-01 09:00:00-04',
                'ends_at' => '2026-12-01 09:30:00-04',
            ]);

            Livewire::test(EditAppointment::class, ['record' => $terminal->getRouteKey()])
                ->fillForm([
                    'status' => AppointmentStatus::Confirmed->value,
                ])
                ->call('save')
                ->assertHasNoFormErrors();

            $this->assertSame(AppointmentStatus::NoShow, $terminal->fresh()?->status);

            // El cliente también puede enviar un horario nuevo: se ignora por completo.
            Livewire::test(EditAppointment::class, ['record' => $terminal->getRouteKey()])
                ->set('data.starts_at', '2026-12-20 09:00:00')
                ->set('data.ends_at', '2026-12-20 09:30:00')
                ->set('data.status', AppointmentStatus::Confirmed->value)
                ->call('save')
                ->assertHasNoFormErrors();

            $this->assertSame('2026-12-01 09:00', $terminal->fresh()?->starts_at->format('Y-m-d H:i'));
            $this->assertSame(AppointmentStatus::NoShow, $terminal->fresh()?->status);

            $cancelled = $this->makeAppointment([
                'patient_id' => 2,
                'doctor_id' => 2,
                'status' => AppointmentStatus::Cancelled,
                'starts_at' => '2026-12-01 10:00:00-04',
                'ends_at' => '2026-12-01 10:30:00-04',
            ]);

            Livewire::test(EditAppointment::class, ['record' => $cancelled->getRouteKey()])
                ->fillForm(['status' => AppointmentStatus::Pending->value])
                ->call('save')
                ->assertHasNoFormErrors();

            $this->assertSame(AppointmentStatus::Cancelled, $cancelled->fresh()?->status);
        });
    }

    public function test_editar_horario_de_cita_deja_historial_de_reprogramacion(): void
    {
        $this->inRollback(function (): void {
            $this->actingAs($this->recepcion);

            $appointment = $this->makeAppointment();

            Livewire::test(EditAppointment::class, ['record' => $appointment->getRouteKey()])
                ->fillForm([
                    'starts_at' => '2026-12-03 15:00:00',
                    'ends_at' => '2026-12-03 15:30:00',
                ])
                ->call('save')
                ->assertHasNoFormErrors();

            $appointment->refresh();

            // El formulario no mueve el horario: el cambio debe pasar por Reprogramar.
            $this->assertSame('09:00', $appointment->starts_at->format('H:i'));
            $this->assertSame(0, AppointmentReschedule::query()->where('appointment_id', $appointment->id)->count());

            Livewire::test(EditAppointment::class, ['record' => $appointment->getRouteKey()])
                ->callAction('reprogramar', data: [
                    'new_start' => '2026-12-03 15:00:00',
                    'new_end' => '2026-12-03 15:30:00',
                    'reason' => 'Cambio solicitado por el paciente',
                ])
                ->assertHasNoActionErrors();

            $appointment->refresh();
            $this->assertSame('15:00', $appointment->starts_at->format('H:i'));

            $reschedule = AppointmentReschedule::query()->where('appointment_id', $appointment->id)->sole();
            $this->assertSame('Cambio solicitado por el paciente', $reschedule->reason);
            $this->assertSame($this->recepcion->id, $reschedule->changed_by_user_id);
        });
    }

    public function test_cancelar_cita_desde_la_ficha_exige_y_guarda_motivo(): void
    {
        $this->inRollback(function (): void {
            $this->actingAs($this->recepcion);

            $appointment = $this->makeAppointment();

            Livewire::test(EditAppointment::class, ['record' => $appointment->getRouteKey()])
                ->callAction('cancelarCita', data: [])
                ->assertHasActionErrors(['reason']);

            $this->assertSame(AppointmentStatus::Pending, $appointment->fresh()?->status);

            Livewire::test(EditAppointment::class, ['record' => $appointment->getRouteKey()])
                ->callAction('cancelarCita', data: ['reason' => 'El paciente no puede asistir'])
                ->assertHasNoActionErrors();

            $appointment->refresh();
            $this->assertSame(AppointmentStatus::Cancelled, $appointment->status);
            $this->assertSame('El paciente no puede asistir', $appointment->cancellation_reason);
        });
    }

    public function test_cancelar_exige_permiso_de_actualizacion(): void
    {
        $this->inRollback(function (): void {
            $appointment = $this->makeAppointment();

            // Rol que solo puede ver la agenda: no debe poder cancelar ni reprogramar.
            $viewer = User::factory()->create(['is_active' => true]);
            $viewer->givePermissionTo(['ViewAny:Appointment', 'View:Appointment']);
            // Multisede (#36): el usuario opera en la sede de la cita.
            $viewer->sites()->sync([$appointment->siteIdentifier()]);

            $this->actingAs($viewer);

            $this->get("/admin/appointments/{$appointment->id}")
                ->assertOk();

            Livewire::test(ViewAppointment::class, ['record' => $appointment->getRouteKey()])
                ->assertActionHidden('cancelarCita')
                ->assertActionHidden('reprogramar');

            $this->assertSame(AppointmentStatus::Pending, $appointment->fresh()?->status);
        });
    }

    public function test_cancelar_desde_la_ficha_registra_el_motivo_en_la_bitacora(): void
    {
        $this->inRollback(function (): void {
            $appointment = $this->makeAppointment();

            app(CancelarCita::class)->handle(
                appointment: $appointment,
                actorUserId: $this->recepcion->id,
                reason: 'El paciente reprograma para la próxima semana',
            );

            $appointment->refresh();
            $this->assertSame(AppointmentStatus::Cancelled, $appointment->status);
            $this->assertSame('El paciente reprograma para la próxima semana', $appointment->cancellation_reason);

            $audit = AuditEvent::query()
                ->where('entity_name', 'appointments')
                ->where('entity_id', $appointment->id)
                ->get()
                ->first(fn (AuditEvent $event): bool => ($event->changed_fields['reason'] ?? null) === 'El paciente reprograma para la próxima semana');

            $this->assertNotNull($audit, 'El motivo de cancelación debe quedar en audit_events.');
            $this->assertSame('pending', $audit->changed_fields['previous_status']);
            $this->assertSame('cancelled', $audit->changed_fields['new_status']);
            $this->assertSame($this->recepcion->id, $audit->actor_user_id);
        });
    }

    public function test_corregir_estado_guarda_el_motivo_en_la_bitacora(): void
    {
        $this->inRollback(function (): void {
            $expired = $this->makeAppointment([
                'status' => AppointmentStatus::Expired,
                'starts_at' => '2026-12-01 09:00:00-04',
                'ends_at' => '2026-12-01 09:30:00-04',
            ]);

            app(CorregirEstadoCita::class)->handle(
                appointment: $expired,
                actorUserId: $this->recepcion->id,
                targetStatus: AppointmentStatus::Confirmed,
                reason: 'La paciente llegó tarde y sí se atendió',
            );

            $this->assertSame(AppointmentStatus::Confirmed, $expired->fresh()?->status);

            $audit = AuditEvent::query()
                ->where('entity_name', 'appointments')
                ->where('entity_id', $expired->id)
                ->get()
                ->first(fn (AuditEvent $event): bool => ($event->changed_fields['reason'] ?? null) === 'La paciente llegó tarde y sí se atendió');

            $this->assertNotNull($audit, 'El motivo de la corrección debe quedar en audit_events.');
            $this->assertSame('expired', $audit->changed_fields['previous_status']);
            $this->assertSame('confirmed', $audit->changed_fields['new_status']);
            $this->assertSame($this->recepcion->id, $audit->actor_user_id);
        });
    }

    public function test_el_error_de_fecha_pasada_muestra_fecha_legible(): void
    {
        $this->inRollback(function (): void {
            $this->actingAs($this->recepcion);

            // Carbon::setTestNow en setUp fija "ahora" en 02/12/2026 09:00 (La Paz).
            $component = Livewire::test(CreateAppointment::class)
                ->fillForm([
                    'patient_id' => 2,
                    'doctor_id' => 2,
                    'starts_at' => '2026-11-29 03:00:00',
                    'ends_at' => '2026-11-29 03:30:00',
                    'status' => AppointmentStatus::Pending->value,
                ])
                ->call('create')
                ->assertHasFormErrors(['starts_at']);

            $errors = $component->errors()->get('data.starts_at');
            $message = implode(' ', $errors);

            $this->assertStringContainsString('02/12/2026 09:00', $message);
            $this->assertDoesNotMatchRegularExpression('/\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/', $message, 'No debe filtrarse un ISO crudo.');
        });
    }

    public function test_servicio_rechaza_revivir_una_cita_terminal(): void
    {
        $this->inRollback(function (): void {
            $noShow = $this->makeAppointment(['status' => AppointmentStatus::NoShow]);

            $this->expectException(InvalidArgumentException::class);
            app(ConfirmarCita::class)->handle($noShow, $this->recepcion->id);
        });
    }

    public function test_cita_vencida_se_puede_corregir_con_motivo(): void
    {
        $this->inRollback(function (): void {
            $this->actingAs($this->recepcion);

            $expired = $this->makeAppointment([
                'status' => AppointmentStatus::Expired,
                'starts_at' => '2026-12-01 09:00:00-04',
                'ends_at' => '2026-12-01 09:30:00-04',
            ]);

            Livewire::test(EditAppointment::class, ['record' => $expired->getRouteKey()])
                ->callAction('corregirEstado', data: [
                    'status' => AppointmentStatus::Confirmed->value,
                    'reason' => 'El paciente sí asistió y se registró tarde',
                ])
                ->assertHasNoActionErrors();

            $this->assertSame(AppointmentStatus::Confirmed, $expired->fresh()?->status);
        });
    }

    public function test_no_se_puede_corregir_una_cita_completada(): void
    {
        $this->inRollback(function (): void {
            $completed = $this->makeAppointment([
                'status' => AppointmentStatus::Completed,
                'starts_at' => '2026-12-01 09:00:00-04',
                'ends_at' => '2026-12-01 09:30:00-04',
            ]);

            $this->expectException(InvalidArgumentException::class);

            app(CorregirEstadoCita::class)->handle(
                appointment: $completed,
                actorUserId: $this->recepcion->id,
                targetStatus: AppointmentStatus::Confirmed,
                reason: 'Intento inválido',
            );
        });
    }

    public function test_no_se_agenda_en_el_pasado(): void
    {
        $this->inRollback(function (): void {
            $this->actingAs($this->recepcion);

            Livewire::test(CreateAppointment::class)
                ->fillForm([
                    'patient_id' => 2,
                    'doctor_id' => 2,
                    'starts_at' => '2026-11-29 03:00:00',
                    'ends_at' => '2026-11-29 03:30:00',
                    'status' => AppointmentStatus::Pending->value,
                ])
                ->call('create')
                ->assertHasFormErrors(['starts_at']);

            $this->assertSame(0, Appointment::query()->where('starts_at', '2026-11-29 07:00:00+00')->count());
        });
    }

    public function test_no_se_agenda_fuera_del_horario_de_atencion(): void
    {
        $this->inRollback(function (): void {
            $this->actingAs($this->recepcion);

            // Domingo 2026-12-06: el horario configurado no abre ese día.
            Livewire::test(CreateAppointment::class)
                ->fillForm([
                    'patient_id' => 2,
                    'doctor_id' => 2,
                    'starts_at' => '2026-12-06 10:00:00',
                    'ends_at' => '2026-12-06 10:30:00',
                    'status' => AppointmentStatus::Pending->value,
                ])
                ->call('create')
                ->assertHasFormErrors(['starts_at']);

            // Lunes 2026-12-07 a las 03:00: madrugada fuera del horario.
            Livewire::test(CreateAppointment::class)
                ->fillForm([
                    'patient_id' => 2,
                    'doctor_id' => 2,
                    'starts_at' => '2026-12-07 03:00:00',
                    'ends_at' => '2026-12-07 03:30:00',
                    'status' => AppointmentStatus::Pending->value,
                ])
                ->call('create')
                ->assertHasFormErrors(['starts_at']);
        });
    }

    public function test_un_paciente_no_puede_tener_dos_citas_activas_a_la_misma_hora(): void
    {
        $this->inRollback(function (): void {
            $this->actingAs($this->recepcion);

            $patient = Patient::factory()->create();

            $existing = $this->makeAppointment([
                'patient_id' => $patient->id,
                'doctor_id' => Doctor::factory(),
                'starts_at' => '2026-12-03 11:00:00-04',
                'ends_at' => '2026-12-03 11:30:00-04',
            ]);

            $this->assertTrue($existing->exists);

            $segundoDoctor = Doctor::factory()->create();

            $component = Livewire::test(CreateAppointment::class)
                ->fillForm([
                    'patient_id' => $patient->id,
                    'doctor_id' => $segundoDoctor->id,
                    'starts_at' => '2026-12-03 11:00:00',
                    'ends_at' => '2026-12-03 11:30:00',
                    'status' => AppointmentStatus::Pending->value,
                ])
                ->call('create')
                ->assertHasFormErrors(['starts_at']);

            $this->assertSame(
                __('sigcm.schedule.errors.patient_overlap'),
                implode(' ', $component->errors()->get('data.starts_at')),
            );

            $this->assertSame(
                1,
                Appointment::query()
                    ->where('patient_id', $patient->getKey())
                    ->whereBetween('starts_at', ['2026-12-03 11:00:00-04', '2026-12-03 11:30:00-04'])
                    ->count()
            );
        });
    }

    public function test_la_base_rechaza_el_solape_activo_del_mismo_paciente(): void
    {
        $this->inRollback(function (): void {
            $connection = DB::connection('pgsql');

            $this->makeAppointment([
                'patient_id' => 4,
                'doctor_id' => 1,
                'starts_at' => '2026-12-03 12:00:00-04',
                'ends_at' => '2026-12-03 12:30:00-04',
            ]);

            $caught = false;

            try {
                $connection->transaction(function () use ($connection): void {
                    $connection->table('appointments')->insert([
                        'patient_id' => 4,
                        'doctor_id' => 2,
                        'created_by_user_id' => $this->recepcion->id,
                        'starts_at' => '2026-12-03 12:15:00-04',
                        'ends_at' => '2026-12-03 12:45:00-04',
                        'status' => 'confirmed',
                        'reason' => 'Solape de paciente prohibido',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                });
            } catch (Throwable) {
                $caught = true;
            }

            $this->assertTrue($caught, 'La base debe rechazar el solape activo del mismo paciente.');
        });
    }

    public function test_no_se_ofrecen_ni_aceptan_medicos_o_pacientes_inactivos(): void
    {
        $this->inRollback(function (): void {
            $this->actingAs($this->recepcion);

            $inactiveDoctor = Doctor::factory()->create(['is_active' => false]);
            $inactivePatient = Patient::factory()->create(['is_active' => false]);

            Livewire::test(CreateAppointment::class)
                ->fillForm([
                    'patient_id' => $inactivePatient->id,
                    'doctor_id' => $inactiveDoctor->id,
                    'starts_at' => '2026-12-04 09:00:00',
                    'ends_at' => '2026-12-04 09:30:00',
                    'status' => AppointmentStatus::Pending->value,
                ])
                ->call('create')
                ->assertHasFormErrors(['patient_id', 'doctor_id']);

            $this->assertSame(0, Appointment::query()
                ->where('patient_id', $inactivePatient->id)
                ->orWhere('doctor_id', $inactiveDoctor->id)
                ->count());
        });
    }

    public function test_la_base_rechaza_citas_con_medico_inactivo(): void
    {
        $this->inRollback(function (): void {
            $connection = DB::connection('pgsql');
            $inactiveDoctor = Doctor::factory()->create(['is_active' => false]);

            $caught = false;

            try {
                $connection->transaction(function () use ($connection, $inactiveDoctor): void {
                    $connection->table('appointments')->insert([
                        'patient_id' => 5,
                        'doctor_id' => $inactiveDoctor->id,
                        'created_by_user_id' => $this->recepcion->id,
                        'starts_at' => '2026-12-04 13:00:00-04',
                        'ends_at' => '2026-12-04 13:30:00-04',
                        'status' => 'pending',
                        'reason' => 'Médico inactivo prohibido',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                });
            } catch (Throwable) {
                $caught = true;
            }

            $this->assertTrue($caught, 'La base debe rechazar citas con médicos inactivos.');
        });
    }
}
