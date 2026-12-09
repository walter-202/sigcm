<?php

declare(strict_types=1);

namespace App\Support\Cobros;

use App\Models\Site;
use App\Support\Sites\CurrentSite;
use Illuminate\Contracts\Auth\Authenticatable;
use Walter\Cobros\Filament\Contracts\TenantResolver;

/**
 * Adaptador de sede de SIGCM para las pantallas de `walter-202/filament-cobros`.
 */
final readonly class SigcmTenantResolver implements TenantResolver
{
    public function __construct(private CurrentSite $currentSite) {}

    public function currentId(): ?int
    {
        return $this->currentSite->id();
    }

    public function effectiveId(?Authenticatable $user): ?int
    {
        return $this->currentSite->resolveId($user);
    }

    /**
     * @return array<int, string>
     */
    public function options(?Authenticatable $user): array
    {
        return $this->currentSite->availableFor($user)
            ->mapWithKeys(static fn (Site $site): array => [(int) $site->getKey() => (string) $site->name])
            ->all();
    }

    public function name(?int $siteId): string
    {
        if ($siteId === null) {
            return (string) __('cobros-filament::credentials.all_sites');
        }

        $name = Site::query()->whereKey($siteId)->value('name');

        return $name === null ? "Sede #{$siteId}" : (string) $name;
    }

    public function isAll(): bool
    {
        return $this->currentSite->isAll();
    }
}
