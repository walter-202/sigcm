<?php

declare(strict_types=1);

namespace App\Providers;

use App\Listeners\Cobros\AttachPaymentToCashSession;
use App\Models\Charge;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Walter\Cobros\CobrosServiceProvider as CoreCobrosServiceProvider;
use Walter\Cobros\Events\PaymentCompleted;
use Walter\Cobros\Models\Payment;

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
    }

    public function boot(): void
    {
        Event::listen(PaymentCompleted::class, AttachPaymentToCashSession::class);
    }
}
