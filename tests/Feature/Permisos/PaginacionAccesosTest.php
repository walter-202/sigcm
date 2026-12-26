<?php

declare(strict_types=1);

namespace Tests\Feature\Permisos;

use App\Filament\Pages\AccesosClinicos;
use App\Models\AccessEvent;
use App\Models\Patient;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

final class PaginacionAccesosTest extends TestCase
{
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

        for ($n = 0; $n < 21; $n++) {
            DB::table('access_events')->insert([
                'actor_user_id' => auth()->id(), 'actor_roles' => 'super_admin',
                'patient_id' => $this->patient, 'action' => 'view', 'resource' => 'patients',
                'occurred_at' => now()->subMonthsNoOverflow($n % 3),
            ]);
        }
    }

    public function test_navega_sin_contar_el_historial_y_solicita_total_exacto_sin_perder_la_pagina(): void
    {
        $events = AccessEvent::where('patient_id', $this->patient)->latest('id')->get();
        $total = AccessEvent::count();
        $counts = 0;
        DB::listen(static function (QueryExecuted $query) use (&$counts): void {
            if (str_contains($query->sql, 'access_events') && str_contains(strtolower($query->sql), 'count(')) {
                $counts++;
            }
        });

        $page = Livewire::test(AccesosClinicos::class)
            ->assertCanSeeTableRecords($events->take(10), inOrder: true)
            ->assertCanNotSeeTableRecords($events->slice(10))
            ->call('nextPage')
            ->assertCanSeeTableRecords($events->slice(10, 10), inOrder: true)
            ->assertCanNotSeeTableRecords($events->take(10));
        $this->assertSame(0, $counts);

        $page->callTableAction('toggleAccessTotal')
            ->assertCanSeeTableRecords($events->slice(10, 10), inOrder: true);
        $records = $page->instance()->getTableRecords();
        $this->assertInstanceOf(LengthAwarePaginator::class, $records);
        $this->assertSame($total, $records->total());
        $this->assertSame(2, $records->currentPage());

        $page->callTableAction('toggleAccessTotal')->call('previousPage')
            ->assertCanSeeTableRecords($events->take(10), inOrder: true);
        $this->assertInstanceOf(Paginator::class, $page->instance()->getTableRecords());
    }

    public function test_filtrar_o_buscar_devuelve_total_del_conjunto_y_quitar_filtros_recupera_vista_rapida(): void
    {
        $page = Livewire::test(AccesosClinicos::class)
            ->filterTable('patient', ['patient_id' => $this->patient])
            ->assertTableActionHidden('toggleAccessTotal');
        $this->assertSame(21, $page->instance()->getTableRecords()->total());
        $page->resetTableFilters()->assertTableActionVisible('toggleAccessTotal')
            ->searchTable('Nombre inexistente en QA')->assertTableActionHidden('toggleAccessTotal');
        $this->assertSame(0, $page->instance()->getTableRecords()->total());
        $page->searchTable('')->assertTableActionVisible('toggleAccessTotal');
        $this->assertInstanceOf(Paginator::class, $page->instance()->getTableRecords());
    }
}
