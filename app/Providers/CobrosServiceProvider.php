<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Cobros\CurrentSiteTenantResolver;
use Illuminate\Support\ServiceProvider;
use Walter\Cobros\Support\TenantResolver;

/**
 * Cableado mínimo de cobros en SIGCM.
 *
 * Registra el resolutor de sede y apunta la configuración publicada al
 * `CurrentSite` de la app. El resto del módulo (recursos, policies, caja) lo
 * añade el carril de integración.
 */
final class CobrosServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(TenantResolver::class, CurrentSiteTenantResolver::class);

        config(['cobros.tenant.resolver' => CurrentSiteTenantResolver::class]);
    }
}
