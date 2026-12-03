<?php

declare(strict_types=1);

namespace App\Support\Cobros;

use App\Support\Sites\CurrentSite;
use Walter\Cobros\Support\TenantResolver;

/**
 * Adapta la sede actual de SIGCM al contrato de tenant del paquete de cobros.
 *
 * El paquete no conoce `App\`: la app registra esta implementación y así los
 * modelos de cobro filtran por `site_id` sin acoplarse.
 */
final class CurrentSiteTenantResolver implements TenantResolver
{
    public function __construct(private readonly CurrentSite $currentSite) {}

    public function currentId(): ?int
    {
        return $this->currentSite->id();
    }
}
