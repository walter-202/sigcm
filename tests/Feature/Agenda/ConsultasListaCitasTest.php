<?php

declare(strict_types=1);

namespace Tests\Feature\Agenda;

use App\Filament\Resources\Appointments\Pages\ListAppointments;
use App\Models\Appointment;
use App\Models\Charge;
use App\Models\Site;
use App\Models\User;
use App\Support\Sites\ClinicTimezone;
use App\Support\Sites\CurrentSite;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;
use Walter\Cobros\Enums\ChargeState;

final class ConsultasListaCitasTest extends TestCase
{
    use DatabaseTransactions;

    public function test_la_tabla_no_repite_consultas_por_cita_y_respeta_el_estado_del_cobro(): void
    {
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::query()->where('email', 'admin@sigcm.local')->firstOrFail());
        $site = Site::query()->orderBy('id')->firstOrFail();
        app(CurrentSite::class)->set($site->id);
        [$open,$paid] = Appointment::query()->latest('starts_at')->limit(2)->get()->all();
        foreach ([$open, $paid] as $appointment) {
            Charge::query()->create([
                'site_id' => $site->id, 'appointment_id' => $appointment->id,
                'status' => $appointment === $open ? ChargeState::Open : ChargeState::Paid,
                'currency' => 'BOB', 'amount_cents' => 10000,
                'paid_amount_cents' => $appointment === $open ? 0 : 10000, 'concept' => 'Prueba de tabla',
            ]);
        }

        $lookups = ['sites' => 0, 'cobros_charges' => 0];
        DB::listen(static function (QueryExecuted $event) use (&$lookups): void {
            foreach (array_keys($lookups) as $table) {
                if (str_contains($event->sql, 'select * from "'.$table.'" where')) {
                    $lookups[$table]++;
                }
            }
        });

        $page = Livewire::test(ListAppointments::class);
        $this->assertSame(1, $lookups['sites']);
        $this->assertSame(1, $lookups['cobros_charges']);

        $page->assertCanSeeTableRecords([$open, $paid])
            ->assertTableActionVisible('cobrar', $open)
            ->assertTableActionHidden('cobrar', $paid);
    }

    public function test_la_zona_de_la_sede_se_resuelve_de_nuevo_al_cambiar_sede(): void
    {
        $site = Site::query()->orderBy('id')->firstOrFail();
        $otro = Site::query()->create(['code' => 'TESTZ', 'name' => 'Prueba zona', 'timezone' => 'America/Bogota', 'is_active' => true]);
        $actual = app(CurrentSite::class);
        $actual->set($site->id);
        $this->assertSame('America/La_Paz', app(ClinicTimezone::class)->forCurrentSite());
        $actual->set($otro->id);
        $this->assertSame('America/Bogota', app(ClinicTimezone::class)->forCurrentSite());
    }
}
