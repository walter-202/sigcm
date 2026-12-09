<?php

declare(strict_types=1);

namespace Tests\Feature\Calendario;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\AppointmentReschedule;
use App\Models\User;
use App\Settings\ClinicScheduleSettings;
use App\Settings\ClinicScheduleSettingsRepository;
use App\Support\Appointments\Contracts\ClinicHoursProvider;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Agenda\Concerns\CleansClinicSchedule;
use Tests\Feature\Calendario\Concerns\InteractsWithAgendaCalendar;
use Tests\TestCase;

/**
 * Crear desde el calendario y arrastrar/redimensionar aceptan solo bloques
 * futuros, dentro del horario de atención administrado por la UI
 * (`ClinicHoursProvider`) y sin solapar otra cita activa del mismo paciente.
 */
class ReglasDeAgendaEnCalendarioTest extends TestCase
{
    use CleansClinicSchedule;
    use InteractsWithAgendaCalendar;

    private User $recepcion;

    /**
     * Semana de referencia: lun–vie 08:00–12:00 y 14:00–19:00, sábado solo
     * por la mañana y domingo cerrado. Se inyecta por la interfaz que ya
     * consume el formulario, no por configuración.
     *
     * @var array<int, list<array{opens_at: string, closes_at: string}>>
     */
    private array $week = [
        1 => [
            ['opens_at' => '08:00', 'closes_at' => '12:00'],
            ['opens_at' => '14:00', 'closes_at' => '19:00'],
        ],
        2 => [
            ['opens_at' => '08:00', 'closes_at' => '12:00'],
            ['opens_at' => '14:00', 'closes_at' => '19:00'],
        ],
        3 => [
            ['opens_at' => '08:00', 'closes_at' => '12:00'],
            ['opens_at' => '14:00', 'closes_at' => '19:00'],
        ],
        4 => [
            ['opens_at' => '08:00', 'closes_at' => '12:00'],
            ['opens_at' => '14:00', 'closes_at' => '19:00'],
        ],
        5 => [
            ['opens_at' => '08:00', 'closes_at' => '12:00'],
            ['opens_at' => '14:00', 'closes_at' => '19:00'],
        ],
        6 => [
            ['opens_at' => '08:00', 'closes_at' => '12:00'],
        ],
        7 => [],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');

        $this->resetClinicSchedule();

        // Miércoles 02/12/2026 a las 09:00 en La Paz.
        Carbon::setTestNow(Carbon::parse('2026-12-02 09:00:00', 'America/La_Paz'));

        $this->recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();

        app(ClinicScheduleSettingsRepository::class)->put(
            ClinicScheduleSettings::fromArray($this->week)
        );

        app()->forgetInstance(ClinicHoursProvider::class);
    }

    protected function tearDown(): void
    {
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

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function createPayload(array $overrides = []): array
    {
        return [
            'patient_id' => 2,
            'doctor_id' => 2,
            'starts_at' => '2026-12-03 09:00:00',
            'ends_at' => '2026-12-03 09:30:00',
            'status' => AppointmentStatus::Pending->value,
            'reason' => 'Cita creada desde el calendario',
            ...$overrides,
        ];
    }

    public function test_crear_desde_el_calendario_rechaza_una_fecha_pasada(): void
    {
        $this->inRollback(function (): void {
            $this->actingAs($this->recepcion);

            $this->mountCalendar()
                ->callAction('createAppointment', data: $this->createPayload([
                    'starts_at' => '2026-11-30 09:00:00',
                    'ends_at' => '2026-11-30 09:30:00',
                ]))
                ->assertHasFormErrors(['starts_at']);

            $this->assertDatabaseMissing('appointments', [
                'reason' => 'Cita creada desde el calendario',
            ]);
        });
    }

    public function test_crear_desde_el_calendario_rechaza_fuera_del_horario_de_atencion(): void
    {
        $this->inRollback(function (): void {
            $this->actingAs($this->recepcion);

            $rejected = [
                'madrugada' => ['2026-12-03 03:00:00', '2026-12-03 03:30:00'],
                'después del cierre' => ['2026-12-03 20:00:00', '2026-12-03 20:30:00'],
                'domingo cerrado' => ['2026-12-06 09:00:00', '2026-12-06 09:30:00'],
            ];

            foreach ($rejected as $label => [$start, $end]) {
                $this->mountCalendar()
                    ->callAction('createAppointment', data: $this->createPayload([
                        'starts_at' => $start,
                        'ends_at' => $end,
                        'reason' => "Bloque rechazado: {$label}",
                    ]))
                    ->assertHasFormErrors(['starts_at']);

                $this->assertDatabaseMissing('appointments', [
                    'reason' => "Bloque rechazado: {$label}",
                ]);
            }
        });
    }

    public function test_crear_desde_el_calendario_rechaza_el_solape_del_mismo_paciente(): void
    {
        $this->inRollback(function (): void {
            $this->actingAs($this->recepcion);

            $this->appointmentAt('2026-12-03 09:00:00-04', '2026-12-03 09:30:00-04', [
                'patient_id' => 2,
                'doctor_id' => 2,
                'status' => AppointmentStatus::Confirmed,
                'reason' => 'Cita previa del paciente',
            ]);

            $this->mountCalendar()
                ->callAction('createAppointment', data: $this->createPayload([
                    'starts_at' => '2026-12-03 09:15:00',
                    'ends_at' => '2026-12-03 09:45:00',
                ]))
                ->assertHasFormErrors(['starts_at']);

            $this->assertSame(0, Appointment::query()
                ->where('reason', 'Cita creada desde el calendario')
                ->count());
        });
    }

    public function test_crear_desde_el_calendario_acepta_un_bloque_valido(): void
    {
        $this->inRollback(function (): void {
            $this->actingAs($this->recepcion);

            $this->mountCalendar()
                ->callAction('createAppointment', data: $this->createPayload())
                ->assertNotified(__('sigcm.schedule.created_ok'));

            $this->assertDatabaseHas('appointments', [
                'patient_id' => 2,
                'doctor_id' => 2,
                'reason' => 'Cita creada desde el calendario',
            ]);
        });
    }

    public function test_el_clic_en_un_bloque_pasado_no_abre_el_formulario(): void
    {
        $this->inRollback(function (): void {
            $this->actingAs($this->recepcion);

            $calendar = $this->mountCalendar();

            $calendar->call('onDateClickJs', [
                'date' => '2026-11-30T09:00:00-04:00',
                'dateStr' => '2026-11-30',
                'allDay' => false,
                'view' => $this->calendarViewPayload(),
                'tzOffset' => 240,
            ]);

            $this->assertNull($calendar->instance()->getMountedAction());
            $calendar->assertNotified(__('sigcm.schedule.create_error'));

            $calendar->call('onDateClickJs', [
                'date' => '2026-12-06T09:00:00-04:00',
                'dateStr' => '2026-12-06',
                'allDay' => false,
                'view' => $this->calendarViewPayload('2026-12-06', '2026-12-12'),
                'tzOffset' => 240,
            ]);

            $this->assertNull($calendar->instance()->getMountedAction(), 'El domingo está cerrado.');
        });
    }

    public function test_arrastrar_rechaza_pasado_fuera_de_horario_y_solape(): void
    {
        $this->inRollback(function (): void {
            $this->actingAs($this->recepcion);

            $appointment = $this->appointmentAt(
                '2026-12-03 09:00:00-04',
                '2026-12-03 09:30:00-04',
                ['patient_id' => 2, 'doctor_id' => 2, 'status' => AppointmentStatus::Pending],
            );

            $this->appointmentAt('2026-12-04 09:00:00-04', '2026-12-04 09:30:00-04', [
                'patient_id' => 2,
                'doctor_id' => 3,
                'status' => AppointmentStatus::Confirmed,
                'reason' => 'Otra cita del mismo paciente',
            ]);

            $calendar = $this->mountCalendar();
            $event = $this->eventPayload($calendar, $appointment->id);

            $rejected = [
                'pasado' => ['2026-11-30 09:00:00-04', '2026-11-30 09:30:00-04'],
                'fuera de horario' => ['2026-12-03 21:00:00-04', '2026-12-03 21:30:00-04'],
                'solape del paciente' => ['2026-12-04 09:10:00-04', '2026-12-04 09:40:00-04'],
            ];

            foreach ($rejected as $label => [$start, $end]) {
                $this->assertFalse(
                    $calendar->instance()->onEventDropJs($this->dropPayload($event, $start, $end)),
                    "El arrastre debió rechazarse: {$label}",
                );

                $calendar->assertNotified(__('sigcm.schedule.reschedule_error'));

                $this->assertSame(
                    '2026-12-03 09:00:00',
                    $appointment->fresh()?->starts_at?->format('Y-m-d H:i:s'),
                    "La cita se movió pese al rechazo: {$label}",
                );
            }

            // El navegador revierte el evento con el `false`; el servidor no dejó rastro.
            $this->assertSame(0, AppointmentReschedule::query()
                ->where('appointment_id', $appointment->id)
                ->count());
        });
    }

    public function test_arrastrar_redimensionar_y_mover_un_bloque_valido_deja_historial_con_motivo(): void
    {
        $this->inRollback(function (): void {
            $this->actingAs($this->recepcion);

            $appointment = $this->appointmentAt(
                '2026-12-03 09:00:00-04',
                '2026-12-03 09:30:00-04',
                ['patient_id' => 2, 'doctor_id' => 2, 'status' => AppointmentStatus::Pending],
            );

            $calendar = $this->mountCalendar();
            $event = $this->eventPayload($calendar, $appointment->id);

            // Arrastrar al jueves 15:00 (tarde libre en la semana sembrada).
            $this->assertTrue($calendar->instance()->onEventDropJs(
                $this->dropPayload($event, '2026-12-04 15:00:00-04', '2026-12-04 15:30:00-04')
            ));
            $calendar->assertNotified(__('sigcm.schedule.rescheduled_ok'));

            // Redimensionar el fin a 16:00 el mismo día.
            $resizedEvent = $this->eventPayload($calendar, $appointment->id);
            $this->assertTrue($calendar->instance()->onEventResizeJs(
                $this->resizePayload($resizedEvent, '2026-12-04 16:00:00-04')
            ));

            $moved = $appointment->fresh();
            $this->assertSame('2026-12-04 15:00:00', $moved?->starts_at?->format('Y-m-d H:i:s'));
            $this->assertSame('2026-12-04 16:00:00', $moved?->ends_at?->format('Y-m-d H:i:s'));

            $reschedules = AppointmentReschedule::query()
                ->where('appointment_id', $appointment->id)
                ->orderBy('id')
                ->get();

            $this->assertCount(2, $reschedules);
            $this->assertSame(__('sigcm.schedule.reschedule_drag_reason'), $reschedules->first()?->reason);
            $this->assertSame($this->recepcion->id, $reschedules->first()?->changed_by_user_id);
            $this->assertSame('2026-12-04 16:00:00', $reschedules->last()?->new_end?->format('Y-m-d H:i:s'));
        });
    }

    public function test_una_cita_vencida_no_se_puede_arrastrar(): void
    {
        $this->inRollback(function (): void {
            $this->actingAs($this->recepcion);

            $expired = $this->appointmentAt(
                '2026-12-01 09:00:00-04',
                '2026-12-01 09:30:00-04',
                ['patient_id' => 2, 'doctor_id' => 2, 'status' => AppointmentStatus::Expired],
            );

            $calendar = $this->mountCalendar();
            $event = $this->eventPayload($calendar, $expired->id);

            // El evento viaja bloqueado: Guava corta el arrastre y el redimensionado
            // antes de llegar al servidor.
            $this->assertTrue((bool) data_get($event, 'extendedProps.dragLocked'));
            $this->assertTrue((bool) data_get($event, 'extendedProps.resizeLocked'));
            $this->assertFalse((bool) data_get($event, 'startEditable'));
            $this->assertFalse((bool) data_get($event, 'durationEditable'));

            $refused = $calendar->instance()->onEventDropJs(
                $this->dropPayload($event, '2026-12-03 10:00:00-04', '2026-12-03 10:30:00-04')
            );

            $this->assertFalse($refused);

            $this->assertSame('2026-12-01 09:00:00', $expired->fresh()?->starts_at?->format('Y-m-d H:i:s'));
            $this->assertSame(AppointmentStatus::Expired, $expired->fresh()?->currentStatus());
            $this->assertSame(0, AppointmentReschedule::query()
                ->where('appointment_id', $expired->id)
                ->count());
        });
    }

    public function test_la_cita_vencida_solo_ofrece_ver_detalle_en_el_menu(): void
    {
        $this->inRollback(function (): void {
            $this->actingAs($this->recepcion);

            $expired = $this->appointmentAt(
                '2026-12-01 09:00:00-04',
                '2026-12-01 09:30:00-04',
                ['patient_id' => 2, 'doctor_id' => 2, 'status' => AppointmentStatus::Expired],
            );

            $calendar = $this->mountCalendar();

            $menu = $this->contextMenu($calendar, $expired->id)->implode("\n");

            $this->assertStringContainsString(__('sigcm.actions.view_detail'), $menu);

            foreach ([
                __('sigcm.actions.reschedule'),
                __('sigcm.actions.cancel'),
                __('sigcm.actions.confirm'),
                __('sigcm.actions.check_in'),
                __('sigcm.actions.no_show'),
            ] as $forbiddenLabel) {
                $this->assertStringNotContainsString($forbiddenLabel, $menu);
            }
        });
    }

    public function test_la_cita_vencida_se_pinta_con_su_propio_color_y_aparece_en_la_leyenda(): void
    {
        $this->inRollback(function (): void {
            $this->actingAs($this->recepcion);

            $expired = $this->appointmentAt(
                '2026-12-01 09:00:00-04',
                '2026-12-01 09:30:00-04',
                ['patient_id' => 2, 'doctor_id' => 2, 'status' => AppointmentStatus::Expired],
            );
            $pending = $this->appointmentAt(
                '2026-12-03 09:00:00-04',
                '2026-12-03 09:30:00-04',
                ['patient_id' => 3, 'doctor_id' => 2, 'status' => AppointmentStatus::Pending],
            );

            $calendar = $this->mountCalendar();

            $expiredEvent = $this->eventPayload($calendar, $expired->id);
            $pendingEvent = $this->eventPayload($calendar, $pending->id);

            // Colores distintos a los estados ya existentes (pendiente/confirmada/...).
            $this->assertSame('#EDE9FE', data_get($expiredEvent, 'backgroundColor'));
            $this->assertSame('#5B21B6', data_get($expiredEvent, 'textColor'));
            $this->assertNotSame(data_get($pendingEvent, 'backgroundColor'), data_get($expiredEvent, 'backgroundColor'));

            $legend = collect($calendar->instance()->getStatusLegend())
                ->keyBy('label');

            $this->assertTrue($legend->has(__('enums.appointment_status.expired')));
            $this->assertSame('#EDE9FE', data_get($legend->get(__('enums.appointment_status.expired')), 'background'));

            $calendar->assertSee(__('sigcm.schedule.legend_title'));
            $calendar->assertSee(__('enums.appointment_status.expired'));
        });
    }
}
