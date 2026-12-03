<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Scopes\SiteScope;
use App\Support\Sites\SiteDashboardScope;
use Filament\Support\Colors\Color;
use Filament\Widgets\ChartWidget;

class ClinicalActivityByDoctorChartWidget extends ChartWidget
{
    protected static ?int $sort = 3;

    protected static ?bool $isLazyLoaded = false;

    protected int|string|array $columnSpan = 'full';

    public function getHeading(): string
    {
        return __('exportaciones.charts.clinical_activity_by_doctor.heading');
    }

    protected function getType(): string
    {
        return 'bar';
    }

    /**
     * @return array<string, mixed>
     */
    protected function getData(): array
    {
        $siteIds = app(SiteDashboardScope::class)->allowedSiteIds();
        $filter = $siteIds === [] ? [-1] : $siteIds;

        $doctors = Doctor::query()
            ->where('is_active', true)
            // Solo médicos que atienden en las sedes visibles.
            ->when($filter !== null, fn ($query) => $query->whereHas(
                'sites',
                fn ($sites) => $sites->whereIn('sites.id', $filter),
            ))
            ->withCount([
                'medicalConsultations as signed_count' => fn ($query) => $query
                    ->where('status', 'signed')
                    ->when($filter !== null, fn ($inner) => $inner->whereIn(
                        'appointment_id',
                        Appointment::query()
                            ->withoutGlobalScope(SiteScope::class)
                            ->select('id')
                            ->whereIn('site_id', $filter),
                    )),
                'medicalConsultations as draft_count' => fn ($query) => $query
                    ->where('status', 'draft')
                    ->when($filter !== null, fn ($inner) => $inner->whereIn(
                        'appointment_id',
                        Appointment::query()
                            ->withoutGlobalScope(SiteScope::class)
                            ->select('id')
                            ->whereIn('site_id', $filter),
                    )),
            ])
            ->orderBy('id')
            ->limit(8)
            ->get();

        return [
            'datasets' => [
                [
                    'label' => __('exportaciones.charts.clinical_activity_by_doctor.signed'),
                    'data' => $doctors->pluck('signed_count')->map(fn ($value): int => (int) $value)->all(),
                    'backgroundColor' => Color::convertToHex(Color::Teal[600]),
                    'borderRadius' => 4,
                ],
                [
                    'label' => __('exportaciones.charts.clinical_activity_by_doctor.draft'),
                    'data' => $doctors->pluck('draft_count')->map(fn ($value): int => (int) $value)->all(),
                    'backgroundColor' => Color::convertToHex(Color::Amber[500]),
                    'borderRadius' => 4,
                ],
            ],
            'labels' => $doctors->pluck('last_names')->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getOptions(): array
    {
        return [
            'scales' => [
                'x' => [
                    'stacked' => true,
                ],
                'y' => [
                    'stacked' => true,
                    'beginAtZero' => true,
                    'ticks' => [
                        'precision' => 0,
                    ],
                ],
            ],
            'plugins' => [
                'legend' => [
                    'position' => 'bottom',
                ],
            ],
            'maintainAspectRatio' => false,
        ];
    }
}
