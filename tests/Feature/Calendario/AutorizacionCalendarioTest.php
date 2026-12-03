<?php

declare(strict_types=1);

namespace Tests\Feature\Calendario;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Site;
use App\Models\User;
use Carbon\Carbon;
use Guava\Calendar\Enums\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\Feature\Agenda\Concerns\CleansClinicSchedule;
use Tests\Feature\Calendario\Concerns\InteractsWithAgendaCalendar;
use Tests\TestCase;

/**
 * El calendario no puede ser una puerta trasera de la policy: cada acción del
 * menú, el arrastre, el redimensionado y la creación verifican el permiso antes
 * de tocar la cita.
 *
 * El rol se crea al vuelo con solo `ViewAny:Appointment` + `View:Appointment`
 * para reproducir un rol de consulta que hoy no existe en los seeds.
 */
class AutorizacionCalendarioTest extends TestCase
{
    use CleansClinicSchedule;
    use InteractsWithAgendaCalendar;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');

        $this->resetClinicSchedule();

        Carbon::setTestNow(Carbon::parse('2026-12-02 09:00:00', 'America/La_Paz'));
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
     * Usuario con acceso de solo lectura a la agenda: puede ver citas, no modificarlas.
     */
    private function makeReadOnlyUser(): User
    {
        $suffix = uniqid('solo_lectura_', false);

        $role = Role::findOrCreate($suffix, 'web');
        $role->syncPermissions([
            'ViewAny:Appointment',
            'View:Appointment',
        ]);

        $user = User::factory()->create([
            'email' => "{$suffix}@sigcm.local",
            'password' => Hash::make('clave-prueba'),
            'is_active' => true,
        ]);

        $user->assignRole($role);

        // Multisede (#36): el usuario opera en la sede inicial.
        $user->sites()->sync([Site::query()->orderBy('id')->value('id')]);

        return $user;
    }

    public function test_un_rol_sin_update_no_puede_cancelar_confirmar_ni_mover_desde_el_calendario(): void
    {
        $this->inRollback(function (): void {
            $reader = $this->makeReadOnlyUser();

            $appointment = $this->appointmentAt(
                '2026-12-22 09:00:00-04',
                '2026-12-22 09:30:00-04',
                ['status' => AppointmentStatus::Confirmed],
            );

            $this->actingAs($reader);
            $calendar = $this->mountCalendar();

            // Guava solo dibuja las visibles: con solo lectura queda únicamente «Ver detalle».
            $visible = $calendar->instance()->getContextMenuActionsUsing(
                Context::EventClick,
                [
                    'event' => $this->eventPayload($calendar, $appointment->id),
                    'view' => $this->calendarViewPayload(),
                    'tzOffset' => 240,
                ],
            )->implode("\n");

            $this->assertStringContainsString(__('sigcm.actions.view_detail'), $visible);

            foreach ([
                __('sigcm.actions.cancel'),
                __('sigcm.actions.reschedule'),
                __('sigcm.actions.confirm'),
                __('sigcm.actions.check_in'),
                __('sigcm.actions.no_show'),
            ] as $forbiddenLabel) {
                $this->assertStringNotContainsString($forbiddenLabel, $visible);
            }

            // Arrastrar tampoco debe mover la cita: la acción viaja oculta y el
            // servidor devuelve `false` (el JS del calendario revierte el evento).
            $dropped = $this->dropPayload(
                $this->eventPayload($calendar, $appointment->id),
                '2026-12-22 11:00:00-04',
                '2026-12-22 11:30:00-04',
            );

            $guard = (new \ReflectionMethod($calendar->instance(), 'reprogramFromCalendar'))
                ->getClosure($calendar->instance());

            $this->assertFalse($guard($appointment, $dropped['event']['start'], $dropped['event']['end']));

            $calendar->assertNotified(__('sigcm.schedule.errors.permission_denied'));

            $this->assertSame('2026-12-22 09:00:00', $appointment->fresh()?->starts_at?->format('Y-m-d H:i:s'));
        });
    }

    public function test_un_rol_sin_update_no_puede_crear_desde_el_calendario(): void
    {
        $this->inRollback(function (): void {
            $reader = $this->makeReadOnlyUser();

            $this->actingAs($reader);

            $calendar = $this->mountCalendar();

            $calendar->call('onDateClickJs', [
                'date' => '2026-12-22T09:00:00-04:00',
                'dateStr' => '2026-12-22',
                'allDay' => false,
                'view' => $this->calendarViewPayload(),
                'tzOffset' => 240,
            ]);

            $this->assertNull($calendar->instance()->getMountedAction());

            $this->assertSame(
                0,
                Appointment::query()->where('reason', 'Cita de prueba del calendario')->count(),
            );
        });
    }

    public function test_el_rol_de_recepcion_conserva_las_acciones_del_menu(): void
    {
        $this->inRollback(function (): void {
            $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();

            $appointment = $this->appointmentAt(
                '2026-12-22 09:00:00-04',
                '2026-12-22 09:30:00-04',
                ['status' => AppointmentStatus::Confirmed],
            );

            $this->actingAs($recepcion);

            $calendar = $this->mountCalendar();

            $menu = $this->contextMenu($calendar, $appointment->id);

            $this->assertNotEmpty($menu);
            $this->assertSame(range(0, $menu->count() - 1), $menu->keys()->all());
        });
    }
}
