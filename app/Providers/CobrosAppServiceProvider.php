<?php

declare(strict_types=1);

namespace App\Providers;

use App\Enums\NavigationGroup;
use App\Filament\Resources\Charges\ChargeResource;
use App\Listeners\Cobros\AssignReceiptNumber;
use App\Listeners\Cobros\AttachPaymentToCashSession;
use App\Models\Charge;
use App\Models\Payment;
use App\Models\User;
use App\Policies\WebhookCallPolicy;
use App\Support\Cobros\SigcmTenantResolver;
use App\Support\Sites\CurrentSite;
use Filament\Panel;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Walter\Cobros\CobrosServiceProvider as CoreCobrosServiceProvider;
use Walter\Cobros\Events\PaymentCompleted;
use Walter\Cobros\Filament\CobrosPlugin;
use Walter\Cobros\Filament\Contracts\TenantResolver;
use Walter\Cobros\Models\WebhookCall;
use Walter\Cobros\Siat\Filament\SiatFilamentPlugin;

/**
 * Cableado de cobros en SIGCM (#37–#40).
 *
 * El carril Core dejó el resolutor de sede; aquí se enganchan los listeners de
 * la app y, más adelante, los recursos Filament. Vive en su propio provider para
 * no tocar `AdminPanelProvider` ni el de Core.
 */
final class CobrosAppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // La app usa sus propios modelos de cobro y pago para poder añadir el
        // estado `pending_verification` sin tocar el paquete.
        CoreCobrosServiceProvider::useChargeModel(Charge::class);
        CoreCobrosServiceProvider::usePaymentModel(Payment::class);
        $this->app->singleton(TenantResolver::class, SigcmTenantResolver::class);

        // Las pantallas de cobros (paquete `walter-202/filament-cobros`) se
        // añaden al panel sin tocar `AdminPanelProvider`. Debe registrarse en
        // `register()`: cuando Filament construye el panel (en el boot de sus
        // providers) la lista de plugins ya tiene que estar disponible.
        if ((bool) config('cobros-filament.enabled', true)) {
            Panel::configureUsing(function (Panel $panel): void {
                if ($panel->getId() === (string) config('cobros-filament.panel', 'admin')) {
                    $panel->plugin(
                        CobrosPlugin::make()
                            ->navigationGroup(NavigationGroup::Billing)
                            ->chargesIndexUrl(static fn (): string => ChargeResource::getUrl('index')),
                    );

                    $panel->plugin(
                        SiatFilamentPlugin::make()
                            ->navigationGroup(NavigationGroup::Billing)
                            ->readOnlyBySite()
                            ->authorizeInvoicesUsing(static fn (mixed $user): bool => $user instanceof User
                                && $user->is_active && $user->hasRole('super_admin') && $user->can('ViewAny:Charge'))
                            ->currentSiteResolver(static function (): ?int {
                                $sites = app(CurrentSite::class);
                                $site = $sites->id();

                                return $site !== null && $sites->availableFor(auth()->user())->contains('id', $site) ? $site : null;
                            }),
                    );
                }
            });
        }
    }

    public function boot(): void
    {
        Gate::policy(WebhookCall::class, WebhookCallPolicy::class);

        Event::listen(PaymentCompleted::class, AttachPaymentToCashSession::class);
        // P0-B: el número de recibo se asigna al completarse el pago (QR incluido).
        Event::listen(PaymentCompleted::class, AssignReceiptNumber::class);

        // `PaymentPendingVerification` no necesita registro: Laravel descubre el
        // listener por el tipo de su `handle()`. Registrarlo aquí además lo
        // duplicaba y la campana recibía el aviso dos veces.
    }
}
