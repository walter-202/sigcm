<?php

namespace App\Providers\Filament;

use App\Actions\Appointments\ListaDeEspera;
use App\Enums\NavigationGroup;
use App\Filament\Pages\Auth\LoginPage;
use App\Filament\Pages\Auth\SetUpMultiFactorAuthenticationPage;
use App\Filament\Resources\Appointments\AppointmentResource;
use App\Filament\Widgets\AccesosRapidosWidget;
use App\Filament\Widgets\AppointmentsByStatusChartWidget;
use App\Filament\Widgets\BorradoresPendientesWidget;
use App\Filament\Widgets\CitasVencidasMedicoWidget;
use App\Filament\Widgets\ClinicalActivityByDoctorChartWidget;
use App\Filament\Widgets\MedicoHoyWidget;
use App\Filament\Widgets\SigcmStatsOverviewWidget;
use App\Http\Middleware\EnforceSessionIdleTimeout;
use App\Http\Middleware\EnsureRoleMultiFactorAuthenticationIsEnabled;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetPostgresAuditActor;
use App\Models\Doctor;
use App\Models\Patient;
use App\Support\Exports\AuditExportRecorder;
use App\Support\Filament\LocalAvatarProvider;
use App\Support\Security\SignatureReauthGuard;
use App\Support\Settings\SettingsAuditRecorder;
use App\Support\Settings\SettingsReader;
use BezhanSalleh\FilamentShield\FilamentShieldPlugin;
use Filament\Actions\Action;
use Filament\Actions\Exports\Models\Export;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\View\PanelsRenderHook;
use Guava\Calendar\CalendarPlugin;
use Illuminate\Auth\Events\Login;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Illuminate\View\View;
use Spatie\LaravelSettings\Events\SavingSettings;
use Walter\Waitlist\Enums\WaitlistStatus;
use Walter\Waitlist\Filament\WaitlistFilamentPlugin;
use Walter\Waitlist\Models\WaitlistEntry;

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

        // Cada cambio de ajustes deja su evento en la bitácora (#35). Se engancha
        // aquí, y no en un provider nuevo, para no tocar bootstrap/providers.php.
        Event::listen(SavingSettings::class, [SettingsAuditRecorder::class, 'record']);
        Event::listen(Login::class, static function (): void {
            session()->forget(EnsureRoleMultiFactorAuthenticationIsEnabled::DEFERRED_SESSION_KEY);
            SignatureReauthGuard::markConfirmed();
        });
    }

    /**
     * Etiqueta en español del rol; deja el nombre formateado si no hay traducción.
     *
     * Las tablas de roles de Shield pintan `Str::headline($name)` con su propio
     * `formatStateUsing`, que sobrescribe cualquier `configureUsing` del panel;
     * para mostrarlo en la UI hay que publicar su `RoleResource` o cambiar el
     * modelo de rol en `config/permission.php` (ambos fuera de este carril).
     */
    public static function roleLabel(string $role): string
    {
        $key = "ajustes.roles.{$role}";

        return Lang::has($key) ? (string) __($key) : Str::headline($role);
    }

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->brandName(fn (): string => app(SettingsReader::class)->brandName())
            ->defaultAvatarProvider(LocalAvatarProvider::class)
            ->login(LoginPage::class)
            ->profile(isSimple: false)
            ->multiFactorAuthentication(
                [
                    AppAuthentication::make()->recoverable(),
                ],
                setUpRequiredAction: SetUpMultiFactorAuthenticationPage::class,
                isRequired: true,
            )
            ->multiFactorAuthenticationRequiredMiddlewareName(EnsureRoleMultiFactorAuthenticationIsEnabled::class)
            ->colors(fn (): array => [
                'primary' => app(SettingsReader::class)->primaryColorPalette(),
            ])
            // El enum fija el orden del menú: Agenda, Atención clínica y Seguridad.
            // Se pasa la clase (no una lista de casos) para que Filament convierta
            // cada caso a su NavigationGroup con la etiqueta del enum.
            ->navigationGroups(NavigationGroup::class)
            ->databaseNotifications()
            ->databaseNotificationsPolling('30s')
            ->globalSearchKeyBindings(['command+k', 'ctrl+k'])
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): View => view('filament.dashboard-layout'))
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverClusters(in: app_path('Filament/Clusters'), for: 'App\Filament\Clusters')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                AccesosRapidosWidget::class,
                MedicoHoyWidget::class,
                BorradoresPendientesWidget::class,
                CitasVencidasMedicoWidget::class,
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
                SecurityHeaders::class,
            ])
            ->plugins([
                WaitlistFilamentPlugin::make()
                    ->navigationGroup(NavigationGroup::Agenda)
                    ->authorizeUsing(fn (mixed $user): bool => app(ListaDeEspera::class)->sede($user) !== null)
                    ->currentSiteResolver(fn (): int => app(ListaDeEspera::class)->sede(auth()->user()) ?? 0)
                    ->configureTableUsing(static function (Table $table): Table {
                        $table->searchPlaceholder(__('espera.search'));
                        $table->getColumn('subscriber_id')?->label(__('sigcm.fields.patient'))
                            ->searchable(query: static fn (Builder $query, string $search): Builder => $query
                                ->whereIn('subscriber_id', Patient::query()->select('id')
                                    ->whereAny(['first_names', 'last_names'], 'ilike', "%{$search}%")));
                        $doctor = $table->getColumn('resource_key');
                        if ($doctor instanceof TextColumn) {
                            $doctor->label(__('sigcm.fields.doctor'))
                                ->searchable(query: static fn (Builder $query, string $search): Builder => $query
                                    ->whereLike('resource_key', "%{$search}%")
                                    ->orWhereIn('resource_key', Doctor::query()->selectRaw("concat('doctor:', id)")
                                        ->whereAny(['first_names', 'last_names'], 'ilike', "%{$search}%")))
                                ->formatStateUsing(fn (WaitlistEntry $record): string => $record->getAttribute('doctor_name') ?? $record->resource_key);
                        }

                        return $table->modifyQueryUsing(fn (Builder $query): Builder => $query->addSelect([
                            'patient_name' => Patient::query()->selectRaw("concat_ws(' ', first_names, last_names)")
                                ->whereColumn('patients.id', 'waitlist_entries.subscriber_id'),
                            'doctor_name' => Doctor::query()->selectRaw("concat_ws(' ', first_names, last_names)")
                                ->whereRaw("concat('doctor:', doctors.id) = waitlist_entries.resource_key"),
                        ]));
                    })
                    ->subscriberLabelUsing(fn (WaitlistEntry $entry): string => $entry->getAttribute('patient_name') ?? __('espera.unknown'))
                    ->bookingActionUsing(fn (): Action => Action::make('prepararCita')
                        ->label(__('espera.book'))
                        ->icon('heroicon-o-calendar-days')
                        ->visible(fn (WaitlistEntry $record): bool => $record->status === WaitlistStatus::Offered
                            && ! $record->offerIsExpired() && $record->slot_starts_at->isFuture())
                        ->url(fn (WaitlistEntry $record): string => AppointmentResource::getUrl('create', ['waitlist' => $record->id]))),
                FilamentShieldPlugin::make()
                    ->navigationGroup(NavigationGroup::Security),
                CalendarPlugin::make(),
            ])
            ->authMiddleware([
                Authenticate::class,
                EnforceSessionIdleTimeout::class,
            ])
            ->strictAuthorization();
    }
}
