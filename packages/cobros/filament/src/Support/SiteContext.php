<?php

declare(strict_types=1);

namespace Walter\Cobros\Filament\Support;

use App\Models\Site;
use App\Support\Sites\CurrentSite;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * Sede actual para las pantallas de cobros.
 *
 * Delega en `App\Support\Sites\CurrentSite` (la app define qué es una sede) y
 * añade lo que la UI necesita: la lista de sedes visibles y la sede efectiva
 * para leer o guardar credenciales.
 *
 * Regla: si el usuario no puede resolver una sede única, la UI pide elegir una;
 * nunca adivina entre varias.
 */
final class SiteContext
{
    public function __construct(private readonly CurrentSite $currentSite) {}

    public function currentId(): ?int
    {
        return $this->currentSite->id();
    }

    /**
     * Sede efectiva para operar: la elegida o, si el usuario solo tiene una, esa.
     */
    public function effectiveId(): ?int
    {
        return $this->currentSite->resolveId(Auth::user());
    }

    /**
     * Sedes que el usuario puede administrar.
     *
     * @return Collection<int, Site>
     */
    public function available(): Collection
    {
        return $this->currentSite->availableFor(Auth::user());
    }

    /**
     * @return array<int, string>
     */
    public function options(): array
    {
        return $this->available()
            ->mapWithKeys(fn (Site $site): array => [(int) $site->getKey() => (string) $site->name])
            ->all();
    }

    public function name(?int $siteId): string
    {
        if ($siteId === null) {
            return (string) __('cobros-filament::credentials.all_sites');
        }

        $name = $this->available()->firstWhere('id', $siteId)?->name
            ?? Site::query()->whereKey($siteId)->value('name');

        return $name === null ? "Sede #{$siteId}" : (string) $name;
    }

    public function isAll(): bool
    {
        return $this->currentSite->isAll();
    }
}
