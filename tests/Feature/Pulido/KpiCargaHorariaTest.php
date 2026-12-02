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
 * El KPI de carga horaria se partía en dos líneas a 1440 px y, con el conteo de
 * citas en el valor, «min» caía fuera de su tarjeta. Ahora el valor es solo la
 * carga horaria («13 h 45 min», tipografía reducida y sin salto de línea) y el
 * número de citas vigentes pasa a la descripción.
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

    public function test_el_valor_es_solo_la_carga_horaria_y_el_conteo_va_en_la_descripcion(): void
    {
        $this->actingAs(User::query()->where('email', 'admin@sigcm.local')->firstOrFail());

        $stat = $this->statDeCargaHoraria();
        $valor = $this->htmlDe($stat->getValue());

        $citas = (int) app(SigcmDatabaseService::class)->getDashboardSummary()['cursor']['citas_activas'];

        // El valor contiene únicamente las horas: nada de «citas».
        $this->assertStringNotContainsString('citas', $valor);
        $this->assertMatchesRegularExpression('/^\d+ h( \d{2} min)?$/', trim(strip_tags($valor)));

        // La descripción sí lleva el conteo de citas vigentes.
        $descripcion = (string) $stat->getDescription();
        $this->assertStringContainsString((string) $citas, $descripcion);
        $this->assertStringContainsString('citas', $descripcion);
    }

    public function test_el_valor_no_admite_saltos_de_linea_y_reduce_la_tipografia(): void
    {
        $this->actingAs(User::query()->where('email', 'admin@sigcm.local')->firstOrFail());

        $valor = $this->htmlDe($this->statDeCargaHoraria()->getValue());

        $this->assertStringContainsString('white-space: nowrap', $valor);
        $this->assertStringContainsString('font-size: 1.5rem', $valor);
        // El valor va en un único span: no hay un contenedor que permita cortar «13 h 45 min».
        $this->assertSame(1, substr_count($valor, '<span'));
    }

    public function test_la_carga_horaria_se_muestra_en_horas_y_minutos(): void
    {
        $this->actingAs(User::query()->where('email', 'admin@sigcm.local')->firstOrFail());

        $horas = (float) app(SigcmDatabaseService::class)->getDashboardSummary()['cursor']['horas_agenda'];
        $totalMinutos = (int) round($horas * 60);
        $horasEnteras = intdiv($totalMinutos, 60);
        $minutos = $totalMinutos % 60;

        $valor = $this->htmlDe($this->statDeCargaHoraria()->getValue());

        if ($minutos === 0) {
            $this->assertStringContainsString("{$horasEnteras} h", $valor);
            $this->assertStringNotContainsString('min', $valor);
        } else {
            $this->assertStringContainsString(
                sprintf('%d h %02d min', $horasEnteras, $minutos),
                $valor,
            );
        }

        $this->assertStringNotContainsString((string) Number::format($horas, 2, locale: 'es'), $valor);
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

    private function htmlDe(mixed $valor): string
    {
        return $valor instanceof Htmlable ? $valor->toHtml() : (string) $valor;
    }
}
