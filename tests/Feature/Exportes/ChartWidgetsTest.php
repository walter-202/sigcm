<?php

declare(strict_types=1);

namespace Tests\Feature\Exportes;

use App\Enums\AppointmentStatus;
use App\Filament\Widgets\AppointmentsByStatusChartWidget;
use App\Filament\Widgets\ClinicalActivityByDoctorChartWidget;
use App\Models\User;
use Filament\Widgets\ChartWidget;
use Livewire\Livewire;
use ReflectionMethod;
use Tests\TestCase;

class ChartWidgetsTest extends TestCase
{
    public function test_los_graficos_son_chart_widget_nativos(): void
    {
        $this->assertInstanceOf(ChartWidget::class, app(AppointmentsByStatusChartWidget::class));
        $this->assertInstanceOf(ChartWidget::class, app(ClinicalActivityByDoctorChartWidget::class));

        $this->assertSame(2, AppointmentsByStatusChartWidget::getSort());
        $this->assertSame(3, ClinicalActivityByDoctorChartWidget::getSort());
    }

    public function test_el_grafico_de_citas_es_un_donut_con_una_etiqueta_por_estado(): void
    {
        $widget = app(AppointmentsByStatusChartWidget::class);
        $type = new ReflectionMethod($widget, 'getType');
        $data = new ReflectionMethod($widget, 'getData');

        $this->assertSame('doughnut', $type->invoke($widget));

        /** @var array{labels: array<int, string>, datasets: array<int, array<string, mixed>>} $chart */
        $chart = $data->invoke($widget);

        $this->assertCount(count(AppointmentStatus::cases()), $chart['labels']);
        $this->assertSame(
            array_map(fn (AppointmentStatus $status): string => $status->getLabel(), AppointmentStatus::cases()),
            $chart['labels'],
        );
        $this->assertCount(count($chart['labels']), $chart['datasets'][0]['data']);
    }

    public function test_el_grafico_por_medico_es_de_barras_con_firmadas_y_borradores(): void
    {
        $widget = app(ClinicalActivityByDoctorChartWidget::class);
        $type = new ReflectionMethod($widget, 'getType');
        $data = new ReflectionMethod($widget, 'getData');

        $this->assertSame('bar', $type->invoke($widget));

        /** @var array{labels: array<int, string>, datasets: array<int, array<string, mixed>>} $chart */
        $chart = $data->invoke($widget);

        $this->assertSame(__('exportaciones.charts.clinical_activity_by_doctor.signed'), $chart['datasets'][0]['label']);
        $this->assertSame(__('exportaciones.charts.clinical_activity_by_doctor.draft'), $chart['datasets'][1]['label']);
        $this->assertLessThanOrEqual(8, count($chart['labels']));
    }

    public function test_el_escritorio_renderiza_los_dos_graficos_nativos(): void
    {
        $this->actingAs(User::query()->where('email', 'admin@sigcm.local')->firstOrFail());

        Livewire::test(AppointmentsByStatusChartWidget::class)
            ->assertOk()
            ->assertSee(__('exportaciones.charts.appointments_by_status.heading'));

        Livewire::test(ClinicalActivityByDoctorChartWidget::class)
            ->assertOk()
            ->assertSee(__('exportaciones.charts.clinical_activity_by_doctor.heading'));
    }
}
