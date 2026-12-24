<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Support\Appointments\AppointmentScope;
use Filament\Support\Colors\Color;
use Filament\Widgets\ChartWidget;

class AppointmentsByStatusChartWidget extends ChartWidget
{
    protected static ?int $sort = 5;

    protected static ?bool $isLazyLoaded = false;

    protected ?string $maxHeight = '280px';

    public function getHeading(): string
    {
        return __('exportaciones.charts.appointments_by_status.heading');
    }

    protected function getType(): string
    {
        return 'doughnut';
    }

    /**
     * @return array<string, mixed>
     */
    protected function getData(): array
    {
        // El médico solo ve sus citas también en el resumen del escritorio.
        $counts = AppointmentScope::apply(Appointment::query())
            ->selectRaw('status, COUNT(*) AS total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        $labels = [];
        $series = [];
        $colors = [];

        foreach (AppointmentStatus::cases() as $status) {
            $labels[] = $status->getLabel();
            $series[] = (int) ($counts[$status->value] ?? 0);
            $colors[] = self::hexFor($status->getColor());
        }

        return [
            'datasets' => [
                [
                    'label' => __('exportaciones.charts.appointments_by_status.heading'),
                    'data' => $series,
                    'backgroundColor' => $colors,
                    'borderColor' => '#ffffff',
                    'borderWidth' => 2,
                ],
            ],
            'labels' => $labels,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getOptions(): array
    {
        return [
            'plugins' => [
                'legend' => [
                    'position' => 'bottom',
                ],
            ],
            'maintainAspectRatio' => false,
        ];
    }

    /**
     * Color de la paleta Filament para cada estado, coherente con `getColor()`.
     */
    private static function hexFor(string $color): string
    {
        $palette = match ($color) {
            'warning' => Color::Amber,
            'info' => Color::Blue,
            'primary' => Color::Teal,
            'success' => Color::Green,
            'danger' => Color::Red,
            default => Color::Gray,
        };

        return Color::convertToHex($palette[600]);
    }
}
