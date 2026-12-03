<?php

declare(strict_types=1);

namespace App\Models\Scopes;

use App\Support\Sites\CurrentSite;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

/**
 * Filtra las citas por la sede actual de la sesión.
 *
 * - Sin sede elegida («Todas») y con `super_admin`: no filtra.
 * - Con sede elegida: solo esa sede.
 * - Cualquier otro rol: siempre acotado a sus sedes asignadas, aunque la sesión
 *   apunte a «Todas» o a una sede que no le pertenece.
 *
 * Se desactiva explícitamente con `withoutGlobalScope(SiteScope::class)` en las
 * consultas de administración que necesitan ver todo (por ejemplo, políticas).
 */
final class SiteScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $user = Auth::user();

        // Sin sesión autenticada (consola, migraciones, pruebas unitarias) no se filtra.
        if ($user === null) {
            return;
        }

        $currentSite = app(CurrentSite::class);
        $siteId = $currentSite->id();

        if ($user->hasRole('super_admin')) {
            if ($siteId !== null) {
                $builder->where($model->qualifyColumn('site_id'), $siteId);
            }

            return;
        }

        $allowed = $user->sites()->pluck('sites.id')->all();

        if ($siteId !== null && in_array($siteId, $allowed, true)) {
            $builder->where($model->qualifyColumn('site_id'), $siteId);

            return;
        }

        $builder->whereIn($model->qualifyColumn('site_id'), $allowed === [] ? [-1] : $allowed);
    }
}
