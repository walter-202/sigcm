<?php

declare(strict_types=1);

namespace Walter\Cobros\Filament\Support;

use Illuminate\Support\Facades\Auth;
use Walter\Cobros\Filament\Contracts\TenantResolver;

/**
 * Sede actual para las pantallas de cobros, resuelta vía {@see TenantResolver}.
 */
final class SiteContext
{
    public function __construct(private readonly TenantResolver $tenants) {}

    public function currentId(): ?int
    {
        return $this->tenants->currentId();
    }

    /**
     * Sede efectiva para operar: la elegida o, si el usuario solo tiene una, esa.
     */
    public function effectiveId(): ?int
    {
        return $this->tenants->effectiveId(Auth::user());
    }

    /**
     * @return array<int, string>
     */
    public function options(): array
    {
        return $this->tenants->options(Auth::user());
    }

    public function name(?int $siteId): string
    {
        return $this->tenants->name($siteId);
    }

    public function isAll(): bool
    {
        return $this->tenants->isAll();
    }
}
