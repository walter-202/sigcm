<?php

declare(strict_types=1);

namespace App\Support\Sites;

use App\Models\Site;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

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

    /**
     * Sedes por usuario memoizadas en esta request.
     *
     * @var array<string, Collection<int, Site>>
     */
    private array $availableCache = [];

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
    /**
     * Sede efectiva para operar: la de la sesión o, si no hay ninguna elegida,
     * la única sede asignada al usuario.
     *
     * El selector solo escribe en la sesión cuando cambia de valor, así que un
     * usuario con una sola sede nunca tendría `id()` y no podría abrir caja.
     *
     * Con `$fallbackToFirst = true` (creación de citas desde consola o
     * seeders), si no hay usuario ni sede resoluble se usa la primera sede, que
     * es el comportamiento histórico de los registros creados sin sesión.
     */
    public function resolveId(?object $user = null, bool $fallbackToFirst = false): ?int
    {
        $selected = $this->id();

        if ($selected !== null) {
            return $selected;
        }

        $user ??= Auth::user();
        $available = $this->availableFor($user);

        if ($available->count() === 1) {
            return (int) $available->first()->getKey();
        }

        if ($fallbackToFirst && ($available->isEmpty() || $available->count() > 1)) {
            // Alta sin sede elegida (consola, seeders o `super_admin` en modo
            // «Todas»): se usa la primera sede, igual que antes.
            $first = $available->isNotEmpty()
                ? (int) $available->first()->getKey()
                : Site::query()->orderBy('id')->value('id');

            return $first === null ? null : (int) $first;
        }

        return null;
    }

    public function isAll(): bool
    {
        return $this->id() === null;
    }

    /**
     * Sedes sobre las que puede operar el usuario indicado.
     *
     * `super_admin` ve todas; el resto, solo las asignadas en `site_user`.
     *
     * Se memoiza por usuario **en la instancia** (una por request): la lista de
     * cobros consulta esta información una vez por fila (políticas y scope de
     * sede) y sin memoización genera decenas de `select exists(... site_user)`
     * idénticas (F9).
     *
     * @return Collection<int, Site>
     */
    public function availableFor(?object $user): Collection
    {
        if ($user === null) {
            return collect();
        }

        $key = $user::class.':'.(string) ($user->getAuthIdentifier() ?? 'guest');

        if (isset($this->availableCache[$key])) {
            return $this->availableCache[$key];
        }

        return $this->availableCache[$key] = $this->queryAvailableFor($user);
    }

    /**
     * Olvida la memoización (cambio de rol o de sedes en la misma request).
     */
    public function forgetAvailable(): void
    {
        $this->availableCache = [];
    }

    /**
     * @return Collection<int, Site>
     */
    private function queryAvailableFor(object $user): Collection
    {
        if (method_exists($user, 'hasRole') && $user->hasRole('super_admin')) {
            return Site::query()->orderBy('name')->get();
        }

        return Site::query()
            ->whereIn('id', $user->sites()->pluck('sites.id'))
            ->orderBy('name')
            ->get();
    }
}
