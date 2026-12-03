<?php

declare(strict_types=1);

namespace App\Support\Sites;

use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;

/**
 * Acota las consultas del escritorio a las sedes que puede ver el usuario.
 *
 * El resumen del tablero usa SQL crudo y vistas restringidas (sin Eloquent), así
 * que no alcanza el global scope de `Appointment`. Este helper devuelve el
 * conjunto de `site_id` permitido —`null` significa «sin filtro», solo para
 * `super_admin` en «Todas las sedes»— y aplica el filtro a un query builder.
 */
final class SiteDashboardScope
{
    /**
     * Sedes incluidas en los KPI, o `null` cuando no debe filtrarse.
     *
     * @return list<int>|null
     */
    public function allowedSiteIds(?object $user = null): ?array
    {
        $user ??= auth()->user();

        if ($user === null) {
            return null;
        }

        if (method_exists($user, 'hasRole') && $user->hasRole('super_admin')) {
            $current = app(CurrentSite::class)->id();

            return $current === null ? null : [$current];
        }

        $allowed = method_exists($user, 'sites')
            ? $user->sites()->pluck('sites.id')->map(static fn ($id): int => (int) $id)->all()
            : [];

        $current = app(CurrentSite::class)->id();

        if ($current !== null && in_array($current, $allowed, true)) {
            return [$current];
        }

        // Sin sede elegida, se muestra el consolidado de sus sedes asignadas.
        return $allowed;
    }

    /**
     * Aplica el filtro de sede a un query builder de la tabla indicada.
     */
    public function apply(QueryBuilder $query, string $column = 'site_id'): QueryBuilder
    {
        $siteIds = $this->allowedSiteIds();

        if ($siteIds === null) {
            return $query;
        }

        return $query->whereIn($column, $siteIds === [] ? [-1] : $siteIds);
    }

    /**
     * `true` cuando el usuario solo puede ver un subconjunto de sedes.
     */
    public function isFiltered(): bool
    {
        return $this->allowedSiteIds() !== null;
    }

    /**
     * Sedes visibles para el usuario (para etiquetas y pruebas).
     *
     * @return Collection<int, int>
     */
    public function siteIds(?object $user = null): Collection
    {
        return collect($this->allowedSiteIds($user) ?? []);
    }
}
