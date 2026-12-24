<?php

namespace App\Filament\Widgets;

use App\Queries\ResumenClinicoDashboardQuery;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Number;

class SigcmStatsOverviewWidget extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    protected static bool $isLazy = false;

    public function getHeading(): ?string
    {
        return __('sigcm.dashboard.heading');
    }

    public function getDescription(): ?string
    {
        return __('sigcm.dashboard.description');
    }

    /**
     * @return array<Stat>
     */
    protected function getStats(): array
    {
        $summary = app(ResumenClinicoDashboardQuery::class)->summary();

        return [
            Stat::make(
                __('sigcm.dashboard.stats.active_doctors'),
                $this->formattedCount((int) $summary['medicos_count'])
            )
                ->description(__('sigcm.dashboard.stats.active_doctors_desc'))
                ->descriptionIcon(Heroicon::OutlinedUserGroup)
                ->color('primary'),

            Stat::make(
                __('sigcm.dashboard.stats.active_schedule'),
                new HtmlString(sprintf(
                    '<span style="white-space: nowrap; font-size: 1.5rem">%s</span>',
                    e($this->formattedHours((float) $summary['cursor']['horas_agenda'])),
                ))
            )
                ->description(__('sigcm.dashboard.stats.active_schedule_desc', [
                    'citas' => $summary['cursor']['citas_activas'],
                ]))
                ->descriptionIcon(Heroicon::OutlinedCalendarDays)
                ->color('warning'),

            Stat::make(
                __('sigcm.dashboard.stats.signed_consultations'),
                $this->formattedCount((int) $summary['cursor']['consultas_firmadas'])
            )
                ->description(__('sigcm.dashboard.stats.signed_consultations_desc', [
                    'expedientes' => $summary['expedientes_count'],
                ]))
                ->descriptionIcon(Heroicon::OutlinedClipboardDocumentList)
                ->color('success'),

            Stat::make(
                $summary['audit_events_scoped']
                    ? __('sedes.dashboard.audit_events_by_site')
                    : __('sigcm.dashboard.stats.audit_events'),
                $this->formattedCount((int) $summary['audit_events_count'])
            )
                ->description($summary['audit_events_scoped']
                    ? __('sedes.dashboard.audit_events_by_site_desc')
                    : __('sigcm.dashboard.stats.audit_events_desc'))
                ->descriptionIcon(Heroicon::OutlinedShieldCheck)
                ->color('info'),
        ];
    }

    /**
     * Contadores del tablero con separador de miles en español.
     */
    private function formattedCount(int $count): string
    {
        return Number::format($count, 0, locale: 'es');
    }

    /**
     * Carga horaria en formato corto y sin punto decimal: «13 h 45 min».
     *
     * La tarjeta es angosta a 1440 px; con dos decimales el valor se partía en
     * dos líneas. Esta forma es más corta, legible y no cambia de ancho por el
     * separador decimal.
     */
    private function formattedHours(float $hours): string
    {
        $totalMinutes = (int) round(max(0, $hours) * 60);
        $wholeHours = intdiv($totalMinutes, 60);
        $minutes = $totalMinutes % 60;

        if ($minutes === 0) {
            return __('sigcm.dashboard.stats.hours_minutes_exact', ['hours' => $wholeHours]);
        }

        return __('sigcm.dashboard.stats.hours_minutes', [
            'hours' => $wholeHours,
            'minutes' => str_pad((string) $minutes, 2, '0', STR_PAD_LEFT),
        ]);
    }
}
