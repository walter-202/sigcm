<?php

declare(strict_types=1);

namespace Tests\Feature\Pulido;

use App\Filament\Widgets\SigcmStatsOverviewWidget;
use App\Models\User;
use App\Services\SigcmDatabaseService;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * El KPI de carga horaria se partía en dos líneas a 1440 px. Ahora el valor es
 * corto («13 h 45 min») y no admite salto de línea.
 */
class KpiCargaHorariaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
    }

    protected function tearDown(): void
    {
        DB::purge('pgsql');

        parent::tearDown();
    }

    private function statDeCargaHoraria(): Stat
    {
        $widget = Livewire::test(SigcmStatsOverviewWidget::class)->instance();
        $stats = \Closure::bind(fn (): array => $this->getStats(), $widget, SigcmStatsOverviewWidget::class)();

        $stat = collect($stats)->first(
            fn (Stat $stat): bool => $stat->getLabel() === __('sigcm.dashboard.stats.active_schedule')
        );

        $this->assertInstanceOf(Stat::class, $stat);

        return $stat;
    }

    public function test_el_valor_del_kpi_no_admite_saltos_de_linea(): void
    {
        $this->actingAs(User::query()->where('email', 'admin@sigcm.local')->firstOrFail());

        $stat = $this->statDeCargaHoraria();

        $this->assertNotNull($stat);

        $valor = $stat->getValue();
        $html = $valor instanceof Htmlable ? $valor->toHtml() : (string) $valor;

        $this->assertStringContainsString('white-space: nowrap', $html);
    }

    public function test_la_carga_horaria_se_muestra_en_horas_y_minutos(): void
    {
        $this->actingAs(User::query()->where('email', 'admin@sigcm.local')->firstOrFail());

        $horas = (float) app(SigcmDatabaseService::class)->getDashboardSummary()['cursor']['horas_agenda'];
        $totalMinutos = (int) round($horas * 60);
        $horasEnteras = intdiv($totalMinutos, 60);
        $minutos = $totalMinutos % 60;

        $stat = $this->statDeCargaHoraria();

        $this->assertNotNull($stat);

        $valor = $stat->getValue();
        $html = $valor instanceof Htmlable ? $valor->toHtml() : (string) $valor;

        if ($minutos === 0) {
            $this->assertStringContainsString("{$horasEnteras} h", $html);
            $this->assertStringNotContainsString('min', $html);
        } else {
            $this->assertStringContainsString(
                sprintf('%d h %02d min', $horasEnteras, $minutos),
                $html,
            );
        }

        $this->assertStringNotContainsString((string) Number::format($horas, 2, locale: 'es'), $html);
    }
}
