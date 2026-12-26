<?php

declare(strict_types=1);

namespace Tests\Feature\Permisos;

use App\Filament\Pages\AccesosClinicos;
use App\Models\AccessEvent;
use App\Models\Patient;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

final class ParticionesAccesosTest extends TestCase
{
    private CarbonImmutable $month;

    private int $patient;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        DB::beginTransaction();
        $this->beforeApplicationDestroyed(static fn () => DB::rollBack());
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::whereEmail('admin@sigcm.local')->firstOrFail());
        $this->patient = Patient::factory()->create()->id;
        $this->month = CarbonImmutable::now('America/La_Paz')->startOfMonth();
    }

    private function access(CarbonImmutable $at): AccessEvent
    {
        $id = DB::table('access_events')->insertGetId([
            'actor_user_id' => auth()->id(), 'actor_roles' => 'super_admin',
            'patient_id' => $this->patient, 'action' => 'view', 'resource' => 'patients',
            'occurred_at' => $at->toIso8601String(),
        ]);

        return AccessEvent::findOrFail($id);
    }

    private function partition(AccessEvent $event): string
    {
        return DB::scalar('select tableoid::regclass::text from access_events where id = ?', [$event->id]);
    }

    public function test_medianoche_boliviana_separa_los_meses_aun_con_sesion_utc_y_reserva_el_id_global(): void
    {
        DB::statement("SET LOCAL TIME ZONE 'UTC'");
        $before = $this->access($this->month->subSecond());
        $after = $this->access($this->month);
        $this->assertSame('access_events_'.$this->month->subMonth()->format('Y_m'), $this->partition($before));
        $this->assertSame('access_events_'.$this->month->format('Y_m'), $this->partition($after));
        $this->assertDatabaseHas('access_event_ids', ['id' => $before->id]);
        try {
            DB::transaction(fn () => DB::table('access_events')->insert([...$after->getAttributes(), 'id' => $before->id]));
            $this->fail('No debe repetirse un ID aunque cambie el mes.');
        } catch (QueryException $exception) {
            $this->assertSame('23505', $exception->getCode());
        }

        $this->assertSame(2, AccessEvent::where('patient_id', $this->patient)->count());
    }

    public function test_fuera_del_horizonte_no_se_pierden_eventos_y_ninguna_hija_admite_mutaciones(): void
    {
        $current = $this->access($this->month);
        $outside = $this->access($this->month->addYears(40));
        $this->assertSame('access_events_default', $this->partition($outside));
        foreach (['access_events', $this->partition($current), 'access_events_default', 'access_event_ids'] as $table) {
            foreach (["UPDATE $table SET id = id WHERE false", "DELETE FROM $table WHERE false", "TRUNCATE TABLE $table"] as $sql) {
                try {
                    DB::transaction(fn () => DB::statement($sql));
                    $this->fail('La bitácora es inmutable incluso al operar sobre una partición.');
                } catch (QueryException $exception) {
                    $this->assertSame('55000', $exception->getCode());
                }
            }
        }
        $this->assertSame($this->patient, $outside->refresh()->patient_id);
    }

    public function test_filtro_por_dia_acota_ambos_extremos_y_permanece_opcional(): void
    {
        $before = $this->access($this->month->subSecond());
        $first = $this->access($this->month);
        $last = $this->access($this->month->endOfDay()->startOfSecond());
        $next = $this->access($this->month->addDay());
        $day = $this->month->toDateString();
        Livewire::test(AccesosClinicos::class)
            ->filterTable('patient', ['patient_id' => $this->patient])
            ->assertCanSeeTableRecords([$before, $first, $last, $next])
            ->filterTable('occurred_at', ['desde' => $day, 'hasta' => $day])
            ->assertCanSeeTableRecords([$first, $last])
            ->assertCanNotSeeTableRecords([$before, $next])
            ->filterTable('occurred_at', ['desde' => null, 'hasta' => $day])
            ->assertCanSeeTableRecords([$before, $first, $last])
            ->assertCanNotSeeTableRecords([$next]);
    }

    public function test_aplicar_rango_invertido_muestra_error_y_conserva_el_filtro_anterior(): void
    {
        $page = Livewire::test(AccesosClinicos::class)
            ->set('tableDeferredFilters.occurred_at', ['desde' => null, 'hasta' => '2026-11-30 00:00:00'])
            ->call('applyTableFilters')->assertHasNoErrors()
            ->assertSet('tableFilters.occurred_at.hasta', '2026-11-30 00:00:00');

        $page->set('tableDeferredFilters.occurred_at', ['desde' => '2026-11-30 00:00:00', 'hasta' => '2026-11-29 00:00:00'])
            ->call('applyTableFilters')->assertHasErrors(['tableDeferredFilters.occurred_at.hasta'])
            ->assertSet('tableFilters.occurred_at.hasta', '2026-11-30 00:00:00')
            ->set('tableDeferredFilters.occurred_at.hasta', '2026-11-30')
            ->call('applyTableFilters')->assertHasNoErrors()
            ->assertSet('tableFilters.occurred_at.desde', '2026-11-30 00:00:00');
    }

    public function test_reversion_y_nueva_preparacion_conservan_eventos_y_secuencia(): void
    {
        $one = $this->access($this->month);
        $two = $this->access($this->month->subYears(3));
        $migration = require database_path('migrations/2026_12_25_210941_partition_access_events_monthly.php');
        $migration->down();
        $this->assertSame('access_events', $this->partition($two));
        $during = $this->access($this->month->addDay());
        $this->assertGreaterThan($two->id, $during->id);
        $migration->up();
        $this->artisan('sigcm:preparar-particiones-accesos')->assertSuccessful();
        $this->assertSame('access_events_'.$this->month->subYears(3)->format('Y_m'), $this->partition($two));
        foreach ([$one, $two, $during] as $row) {
            $this->assertSame($row->getAttributes(), $row->fresh()->getAttributes());
            $this->assertDatabaseHas('access_event_ids', ['id' => $row->id]);
        }
        $this->assertGreaterThan($during->id, $this->access($this->month)->id);
    }
}
