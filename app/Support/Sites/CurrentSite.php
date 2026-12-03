<?php

declare(strict_types=1);

namespace App\Support\Sites;

use App\Models\Site;
use Illuminate\Support\Collection;

/**
 * Sede actual de la sesión.
 *
 * Guarda el `site_id` elegido en la barra superior. `null` significa «Todas» y
 * solo está permitido para `super_admin`. El resto de usuarios opera siempre en
 * una de sus sedes asignadas.
 */
final class CurrentSite
{
    public const string SESSION_KEY = 'sigcm.current_site_id';

    public function id(): ?int
    {
        $value = session(self::SESSION_KEY);

        return $value === null || $value === '' ? null : (int) $value;
    }

    public function set(?int $siteId): void
    {
        if ($siteId === null) {
            session()->forget(self::SESSION_KEY);

            return;
        }

        session([self::SESSION_KEY => $siteId]);
    }

    public function site(): ?Site
    {
        $id = $this->id();

        return $id === null ? null : Site::query()->find($id);
    }

    /**
     * Indica si la sesión está en modo «Todas las sedes».
     */
    public function isAll(): bool
    {
        return $this->id() === null;
    }

    /**
     * Sedes sobre las que puede operar el usuario indicado.
     *
     * `super_admin` ve todas; el resto, solo las asignadas en `site_user`.
     *
     * @return Collection<int, Site>
     */
    public function availableFor(?object $user): Collection
    {
        if ($user === null) {
            return collect();
        }

        if (method_exists($user, 'hasRole') && $user->hasRole('super_admin')) {
            return Site::query()->orderBy('name')->get();
        }

        return Site::query()
            ->whereIn('id', $user->sites()->pluck('sites.id'))
            ->orderBy('name')
            ->get();
    }
}
