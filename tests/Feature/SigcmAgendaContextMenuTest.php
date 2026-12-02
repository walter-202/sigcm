<?php

namespace Tests\Feature;

use App\Enums\AppointmentStatus;
use App\Filament\Widgets\AgendaCalendarWidget;
use App\Models\Appointment;
use App\Models\User;
use Guava\Calendar\Enums\Context;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SigcmAgendaContextMenuTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
    }

    /**
     * Rol y estado de la cita. Recepción y médico tienen permisos distintos: recepción no puede
     * "Atender consulta" y el médico no puede confirmar citas ya confirmadas.
     *
     * @return array<string, array{string, AppointmentStatus}>
     */
    public static function rolesYEstados(): array
    {
        return [
            'recepción con cita pendiente' => ['recepcion@sigcm.local', AppointmentStatus::Pending],
            'recepción con cita confirmada' => ['recepcion@sigcm.local', AppointmentStatus::Confirmed],
            'médico con cita pendiente' => ['medico@sigcm.local', AppointmentStatus::Pending],
            'médico con cita confirmada' => ['medico@sigcm.local', AppointmentStatus::Confirmed],
            'médico con paciente en sala' => ['medico@sigcm.local', AppointmentStatus::CheckedIn],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function eventoDeLaCita(AgendaCalendarWidget $widget, Appointment $appointment): ?array
    {
        return collect($widget->getEventsJs([
            'startStr' => '2026-12-21T00:00:00-04:00',
            'endStr' => '2026-12-27T23:59:59-04:00',
            'tzOffset' => 240,
        ]))->first(fn (array $event): bool => str_contains((string) $event['title'], (string) $appointment->patient?->last_names));
    }

    #[DataProvider('rolesYEstados')]
    public function test_el_menu_de_contexto_de_la_agenda_devuelve_acciones_con_claves_consecutivas(
        string $email,
        AppointmentStatus $status,
    ): void {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $user = User::query()->where('email', $email)->firstOrFail();
            $this->actingAs($user);

            $appointment = Appointment::factory()->create([
                'doctor_id' => 1,
                'patient_id' => 1,
                'starts_at' => '2026-12-22 09:00:00-04',
                'ends_at' => '2026-12-22 09:30:00-04',
                'status' => $status,
                'reason' => 'Cita para el menú de la agenda',
            ]);

            $component = Livewire::test(AgendaCalendarWidget::class);
            $event = $this->eventoDeLaCita($component->instance(), $appointment);

            $this->assertNotNull($event, 'La cita no llegó al calendario.');

            $html = $component->call('getContextMenuActionsUsing', Context::EventClick->value, [
                'event' => $event,
                'view' => ['type' => 'timeGridWeek'],
                'tzOffset' => 240,
            ])->assertOk()->effects['returns'][0];

            // Un arreglo JSON con claves 0..n-1 es lo único que el JS del calendario dibuja:
            // si una acción oculta deja huecos, Livewire serializa un objeto y el menú no aparece.
            $this->assertIsArray($html);
            $this->assertNotEmpty($html);
            $this->assertSame(range(0, count($html) - 1), array_keys($html));
        } finally {
            $connection->rollBack();
        }
    }

    public function test_las_acciones_permitidas_por_rol_aparecen_en_el_menu(): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $appointment = Appointment::factory()->create([
                'doctor_id' => 1,
                'patient_id' => 1,
                'starts_at' => '2026-12-22 09:00:00-04',
                'ends_at' => '2026-12-22 09:30:00-04',
                'status' => AppointmentStatus::Confirmed,
                'reason' => 'Cita confirmada para el menú',
            ]);

            $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $this->actingAs($recepcion);

            $component = Livewire::test(AgendaCalendarWidget::class);
            $event = $this->eventoDeLaCita($component->instance(), $appointment);

            $component->call('getContextMenuActionsUsing', Context::EventClick->value, [
                'event' => $event,
                'view' => ['type' => 'timeGridWeek'],
                'tzOffset' => 240,
            ]);

            $actions = $component->instance()->getContextMenuActionsUsing(Context::EventClick, [
                'event' => $event,
                'view' => ['type' => 'timeGridWeek'],
                'tzOffset' => 240,
            ]);

            $this->assertInstanceOf(Collection::class, $actions);
            $this->assertGreaterThanOrEqual(5, $actions->count());
            $this->assertSame(range(0, $actions->count() - 1), $actions->keys()->all());
        } finally {
            $connection->rollBack();
        }
    }
}
