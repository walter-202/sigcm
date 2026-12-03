<?php

namespace App\Providers\Filament;

use App\Enums\NavigationGroup;
use App\Filament\Widgets\AppointmentsByStatusChartWidget;
use App\Filament\Widgets\ClinicalActivityByDoctorChartWidget;
use App\Filament\Widgets\SigcmStatsOverviewWidget;
use App\Http\Middleware\SetPostgresAuditActor;
use App\Support\Exports\AuditExportRecorder;
use BezhanSalleh\FilamentShield\FilamentShieldPlugin;
use Filament\Actions\Exports\Models\Export;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Widgets\AccountWidget;
use Guava\Calendar\CalendarPlugin;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function boot(): void
    {
        // La exportación de la bitácora queda registrada en audit_events cuando el
        // export se completa, no cuando se crea: si se registra en `created`, el
        // evento nuevo entra en la tabla antes de que el job lea los datos y, con
        // el recorte a `total_rows`, desplaza al evento más antiguo del archivo
        // (el CSV de N eventos perdía el id 1).
        Export::updated(function (Export $export): void {
            if ($export->wasChanged('completed_at') && $export->completed_at !== null) {
                AuditExportRecorder::register($export);
            }
        });
    }

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->brandName(fn (): string => __('sigcm.brand_name'))
            ->login()
            ->colors([
                'primary' => Color::Teal,
            ])
            // El enum fija el orden del menú: Agenda, Atención clínica y Seguridad.
            // Se pasa la clase (no una lista de casos) para que Filament convierta
            // cada caso a su NavigationGroup con la etiqueta del enum.
            ->navigationGroups(NavigationGroup::class)
            ->databaseNotifications()
            ->globalSearchKeyBindings(['command+k', 'ctrl+k'])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                AccountWidget::class,
                SigcmStatsOverviewWidget::class,
                AppointmentsByStatusChartWidget::class,
                ClinicalActivityByDoctorChartWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                SetPostgresAuditActor::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->plugins([
                FilamentShieldPlugin::make()
                    ->navigationGroup(NavigationGroup::Security),
                CalendarPlugin::make(),
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
