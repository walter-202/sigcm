<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Charge;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Cobros (#38): el cobro se crea desde la cita; no se crea ni se borra a mano.
 */
class ChargePolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:Charge');
    }

    /**
     * El cobro debe pertenecer a una sede del usuario (salvo `super_admin`).
     */
    public function view(AuthUser $authUser, Charge $charge): bool
    {
        return $authUser->can('View:Charge')
            && self::belongsToUserSite($authUser, (int) $charge->getAttribute('site_id'));
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:Charge');
    }

    /**
     * Anular un cobro es una operación con dinero: solo administración.
     */
    public function update(AuthUser $authUser, Charge $charge): bool
    {
        return $authUser->can('Update:Charge')
            && method_exists($authUser, 'hasRole')
            && $authUser->hasRole('super_admin')
            && self::belongsToUserSite($authUser, (int) $charge->getAttribute('site_id'));
    }

    public function delete(AuthUser $authUser, Charge $charge): bool
    {
        return false;
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return false;
    }

    /**
     * Sedes del usuario memoizadas por request (F9).
     *
     * La lista de cobros evalúa la policy una vez por fila; sin memoizar, cada
     * fila hacía su propio `select exists(... site_user ...)`.
     *
     * @var \WeakMap<object, list<int>>|null
     */
    private static ?\WeakMap $siteIdsCache = null;

    /**
     * `super_admin` opera en cualquier sede; el resto, solo en las suyas.
     */
    public static function belongsToUserSite(AuthUser $authUser, int $siteId): bool
    {
        if (method_exists($authUser, 'hasRole') && $authUser->hasRole('super_admin')) {
            return true;
        }

        if (! method_exists($authUser, 'sites')) {
            return false;
        }

        self::$siteIdsCache ??= new \WeakMap;

        /** @var list<int> $siteIds */
        $siteIds = self::$siteIdsCache[$authUser] ??= $authUser->sites()
            ->pluck('sites.id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        return in_array($siteId, $siteIds, true);
    }

    /**
     * Olvida la memoización (cambio de sedes del usuario en la misma request).
     */
    public static function forgetSiteCache(): void
    {
        self::$siteIdsCache = null;
    }
}
