<?php

declare(strict_types=1);

namespace Tests\Feature\Ajustes;

use App\Filament\Clusters\Configuracion\Pages\AgendaSettingsPage;
use App\Models\AuditEvent;
use App\Models\User;
use App\Settings\AgendaSettings;
use App\Support\Appointments\AppointmentSchedulePolicy;
use App\Support\Settings\SettingsReader;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class AgendaSettingsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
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

    private function usuario(string $email): User
    {
        return User::query()->where('email', $email)->firstOrFail();
    }

    public function test_solo_super_admin_entra_a_los_ajustes_de_agenda(): void
    {
        $this->enTransaccion(function (): void {
            foreach (['medico@sigcm.local', 'recepcion@sigcm.local'] as $email) {
                Livewire::actingAs($this->usuario($email))
                    ->test(AgendaSettingsPage::class)
                    ->assertForbidden();
            }

            Livewire::actingAs($this->usuario('admin@sigcm.local'))
                ->test(AgendaSettingsPage::class)
                ->assertOk();
        });
    }

    public function test_guardar_agenda_actualiza_los_ajustes_y_deja_el_evento_en_la_bitacora(): void
    {
        $this->enTransaccion(function (): void {
            $admin = $this->usuario('admin@sigcm.local');

            $eventosAntes = AuditEvent::query()->count();

            Livewire::actingAs($admin)
                ->test(AgendaSettingsPage::class)
                ->fillForm([
                    'slot_minutes' => 45,
                    'allowed_slot_minutes' => [30, 45],
                    'expiry_grace_minutes' => 90,
                    'min_booking_lead_minutes' => 15,
                    'max_booking_lead_days' => 30,
                ])
                ->call('save')
                ->assertHasNoFormErrors();

            $settings = app(AgendaSettings::class)->refresh();

            $this->assertSame(45, $settings->slot_minutes);
            $this->assertSame(90, $settings->expiry_grace_minutes);
            $this->assertSame(15, $settings->min_booking_lead_minutes);
            $this->assertSame(30, $settings->max_booking_lead_days);

            $this->assertSame($eventosAntes + 1, AuditEvent::query()->count());

            $event = AuditEvent::query()->latest('id')->firstOrFail();

            $this->assertSame('settings', $event->entity_name);
            $this->assertSame('UPDATE', $event->operation);
            $this->assertSame($admin->id, $event->actor_user_id);
            $this->assertSame('agenda', $event->changed_fields['group']);
            $this->assertContains('slot_minutes', $event->changed_fields['fields']);
            $this->assertSame(30, $event->changed_fields['previous']['slot_minutes']);
            $this->assertSame(45, $event->changed_fields['new']['slot_minutes']);
        });
    }

    public function test_el_horario_de_atencion_sembrado_conserva_los_valores_de_la_migracion(): void
    {
        $this->enTransaccion(function (): void {
            $openings = app(AgendaSettings::class)->openings;

            // El horario por defecto de config/sigcm.php: lunes a sábado.
            foreach ([1, 2, 3, 4, 5, 6] as $day) {
                $this->assertNotEmpty($openings[$day] ?? [], "El día ISO {$day} debe tener tramos.");
            }

            $this->assertEmpty($openings[7] ?? []);
        });
    }

    public function test_cambiar_la_duracion_por_defecto_cambia_el_paso_del_formulario_de_citas(): void
    {
        $this->enTransaccion(function (): void {
            $policy = AppointmentSchedulePolicy::for();

            $this->assertSame(30, $policy->slotMinutes());

            app(AgendaSettings::class)->fill(['slot_minutes' => 45])->save();

            $this->assertSame(45, AppointmentSchedulePolicy::for()->slotMinutes());
            $this->assertSame(45, app(SettingsReader::class)->slotMinutes());
        });
    }

    public function test_cambiar_la_tolerancia_cambia_el_comportamiento_de_cerrar_citas_vencidas(): void
    {
        $this->enTransaccion(function (): void {
            app(AgendaSettings::class)->fill(['expiry_grace_minutes' => 0])->save();

            $this->assertSame(0, AppointmentSchedulePolicy::for()->toleranceMinutes());

            app(AgendaSettings::class)->fill(['expiry_grace_minutes' => 240])->save();

            $this->assertSame(240, AppointmentSchedulePolicy::for()->toleranceMinutes());
        });
    }
}
