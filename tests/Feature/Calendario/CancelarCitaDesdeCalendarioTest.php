<?php

declare(strict_types=1);

namespace Tests\Feature\Calendario;

use App\Enums\AppointmentStatus;
use App\Models\AuditEvent;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Agenda\Concerns\CleansClinicSchedule;
use Tests\Feature\Calendario\Concerns\InteractsWithAgendaCalendar;
use Tests\TestCase;

/**
 * Cancelar desde el menú del calendario debe exigir motivo y delegar en la misma
 * acción auditada que usa el Resource de citas (`CancelarCita`).
 */
class CancelarCitaDesdeCalendarioTest extends TestCase
{
    use CleansClinicSchedule;
    use InteractsWithAgendaCalendar;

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

    public function test_cancelar_desde_el_calendario_exige_el_motivo(): void
    {
        $this->inRollback(function (): void {
            $this->actingAs($this->recepcion);

            $appointment = $this->appointmentAt(
                '2026-12-22 09:00:00-04',
                '2026-12-22 09:30:00-04',
                ['status' => AppointmentStatus::Confirmed],
            );

            $calendar = $this->mountCalendar();

            $calendar
                ->call('onEventClickJs', [
                    'event' => $this->eventPayload($calendar, $appointment->id),
                    'tzOffset' => 240,
                    'view' => $this->calendarViewPayload(),
                ], 'cancelarCita')
                ->assertActionMounted('cancelarCita')
                ->callMountedAction()
                ->assertHasFormErrors(['reason']);

            $unchanged = $appointment->fresh();
            $this->assertSame(AppointmentStatus::Confirmed, $unchanged?->currentStatus());
            $this->assertNull($unchanged?->cancellationReason());
        });
    }

    public function test_cancelar_desde_el_calendario_guarda_motivo_y_lo_audita(): void
    {
        $this->inRollback(function (): void {
            $this->actingAs($this->recepcion);

            $appointment = $this->appointmentAt(
                '2026-12-22 09:00:00-04',
                '2026-12-22 09:30:00-04',
                ['status' => AppointmentStatus::Confirmed],
            );

            $calendar = $this->mountCalendar();

            $calendar
                ->call('onEventClickJs', [
                    'event' => $this->eventPayload($calendar, $appointment->id),
                    'tzOffset' => 240,
                    'view' => $this->calendarViewPayload(),
                ], 'cancelarCita')
                ->assertActionMounted('cancelarCita')
                ->fillForm(['reason' => 'El paciente no podrá asistir'])
                ->assertHasNoFormErrors()
                ->callMountedAction()
                ->assertNotified(__('sigcm.schedule.cancelled_ok'));

            $cancelled = $appointment->fresh();
            $this->assertSame(AppointmentStatus::Cancelled, $cancelled?->currentStatus());
            $this->assertSame('El paciente no podrá asistir', $cancelled?->cancellationReason());

            // Misma evidencia que deja el Resource: evento de auditoría con el motivo y el actor.
            $this->assertTrue(AuditEvent::query()
                ->where('entity_name', 'appointments')
                ->where('entity_id', $appointment->id)
                ->where('actor_user_id', $this->recepcion->id)
                ->where('operation', 'UPDATE')
                ->where('changed_fields->reason', 'El paciente no podrá asistir')
                ->where('changed_fields->new_status', AppointmentStatus::Cancelled->value)
                ->exists());
        });
    }

    public function test_el_menu_de_cancelar_ofrece_el_campo_de_motivo_obligatorio(): void
    {
        $this->inRollback(function (): void {
            $this->actingAs($this->recepcion);

            $appointment = $this->appointmentAt(
                '2026-12-22 09:00:00-04',
                '2026-12-22 09:30:00-04',
                ['status' => AppointmentStatus::Pending],
            );

            $calendar = $this->mountCalendar();

            $calendar
                ->call('onEventClickJs', [
                    'event' => $this->eventPayload($calendar, $appointment->id),
                    'tzOffset' => 240,
                    'view' => $this->calendarViewPayload(),
                ], 'cancelarCita')
                ->assertActionMounted('cancelarCita')
                ->assertSchemaComponentExists('reason')
                ->fillForm(['reason' => ''])
                ->callMountedAction()
                ->assertHasFormErrors(['reason']);

            $this->assertSame(AppointmentStatus::Pending, $appointment->fresh()?->currentStatus());
        });
    }
}
