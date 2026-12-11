<?php

declare(strict_types=1);

namespace App\Support\Users;

use App\Models\Site;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use InvalidArgumentException;
use Spatie\Permission\Models\Role;

/**
 * Reglas de asignación de roles, sedes y estado de una cuenta.
 *
 * Un `admin_sede` solo gestiona su propia sede; estas guardas previenen
 * escaladas de privilegios en el servidor cuando el request intenta enviar
 * roles, sedes o estados no mostrados en el selector.
 */
final class UserAssignmentGuard
{
    /** @var list<string> */
    public const array ADMIN_SEDE_GRANTABLE_ROLES = [
        RolesAndPermissionsSeeder::RECEPCION_ROLE,
        RolesAndPermissionsSeeder::MEDICO_ROLE,
    ];

    public static function isSuperAdmin(?User $actor): bool
    {
        return $actor instanceof User && $actor->hasRole(RolesAndPermissionsSeeder::SUPER_ADMIN_ROLE);
    }

    public static function isSiteAdmin(?User $actor): bool
    {
        return $actor instanceof User
            && $actor->hasRole(RolesAndPermissionsSeeder::ADMIN_SEDE_ROLE)
            && ! self::isSuperAdmin($actor);
    }

    public static function canManageAccount(?User $actor, ?User $target): bool
    {
        if (! $actor instanceof User) {
            return false;
        }

        if (self::isSuperAdmin($actor)) {
            return true;
        }

        if (! self::isSiteAdmin($actor)) {
            return false;
        }

        if ($target === null || (int) $actor->getKey() === (int) $target->getKey()) {
            return true;
        }

        if ($target->hasRole(RolesAndPermissionsSeeder::SUPER_ADMIN_ROLE)) {
            return false;
        }

        return self::sharesAnySite($actor, $target);
    }

    /**
     * @return list<string>
     */
    public static function assignableRoleNames(?User $actor): array
    {
        if (self::isSuperAdmin($actor)) {
            return Role::query()->orderBy('name')->pluck('name')->all();
        }

        return self::isSiteAdmin($actor) ? self::ADMIN_SEDE_GRANTABLE_ROLES : [];
    }

    /**
     * @return list<int>
     */
    public static function assignableSiteIds(?User $actor): array
    {
        if (! $actor instanceof User) {
            return [];
        }

        if (self::isSuperAdmin($actor)) {
            return self::toIntList(Site::query()->orderBy('name')->pluck('id'));
        }

        if (! self::isSiteAdmin($actor)) {
            return [];
        }

        return self::toIntList($actor->sites()->orderBy('name')->pluck('sites.id'));
    }

    /**
     * @param  list<int|string>  $roleIds
     * @param  list<int|string>  $siteIds
     *
     * @throws InvalidArgumentException
     */
    public static function assertPayload(
        ?User $actor,
        ?User $target,
        array $roleIds,
        array $siteIds,
        bool $isActive,
    ): void {
        if (! $actor instanceof User) {
            throw new InvalidArgumentException(__('sigcm.users.errors.not_allowed'));
        }

        if (self::isSuperAdmin($actor)) {
            return;
        }

        if (! self::canManageAccount($actor, $target)) {
            throw new InvalidArgumentException(__('sigcm.users.errors.account_out_of_scope'));
        }

        if ($target instanceof User && (int) $actor->getKey() === (int) $target->getKey()) {
            self::assertSelfUnchanged($target, $roleIds, $siteIds, $isActive);

            return;
        }

        self::assertRolesAllowed($actor, $roleIds);
        self::assertSitesAllowed($actor, $siteIds);
        self::assertCanSetActive($isActive);
    }

    /**
     * @param  list<int|string>  $roleIds
     *
     * @throws InvalidArgumentException
     */
    public static function assertRolesAllowed(?User $actor, array $roleIds): void
    {
        $allowedIds = self::toIntList(
            Role::query()->whereIn('name', self::assignableRoleNames($actor))->pluck('id'),
        );

        self::assertSubsetAllowed(
            self::toIntList($roleIds),
            $allowedIds,
            'sigcm.users.errors.role_required',
            'sigcm.users.errors.role_not_allowed',
        );
    }

    /**
     * @param  list<int|string>  $siteIds
     *
     * @throws InvalidArgumentException
     */
    public static function assertSitesAllowed(?User $actor, array $siteIds): void
    {
        self::assertSubsetAllowed(
            self::normalizedIds($siteIds),
            self::assignableSiteIds($actor),
            'sigcm.users.errors.site_required',
            'sigcm.users.errors.site_not_allowed',
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    public static function assertCanSetActive(bool $isActive): void
    {
        if (! $isActive) {
            throw new InvalidArgumentException(__('sigcm.users.errors.deactivate_not_allowed'));
        }
    }

    /**
     * @throws InvalidArgumentException
     */
    public static function assertSiteAssignable(?User $actor, mixed $siteId): void
    {
        if (self::isSuperAdmin($actor)) {
            return;
        }

        if (! self::isSiteAdmin($actor)) {
            throw new InvalidArgumentException(__('servicios.prices.site_not_allowed'));
        }

        $normalized = $siteId === null || $siteId === '' ? null : (int) $siteId;

        if ($normalized === null) {
            throw new InvalidArgumentException(__('servicios.prices.base_price_not_allowed'));
        }

        if (! in_array($normalized, self::assignableSiteIds($actor), true)) {
            throw new InvalidArgumentException(__('servicios.prices.site_not_allowed'));
        }
    }

    /**
     * @param  list<int|string>  $roleIds
     * @param  list<int|string>  $siteIds
     */
    private static function assertSelfUnchanged(User $target, array $roleIds, array $siteIds, bool $isActive): void
    {
        if (self::normalizedIds($target->roles()->pluck('roles.id')) !== self::normalizedIds($roleIds)
            || self::normalizedIds($target->sites()->pluck('sites.id')) !== self::normalizedIds($siteIds)) {
            throw new InvalidArgumentException(__('sigcm.users.errors.self_edit_not_allowed'));
        }

        if ($isActive !== (bool) $target->getAttribute('is_active')) {
            throw new InvalidArgumentException(__('sigcm.users.errors.deactivate_not_allowed'));
        }
    }

    /**
     * @param  list<int>  $submitted
     * @param  list<int>  $allowed
     */
    private static function assertSubsetAllowed(array $submitted, array $allowed, string $requiredKey, string $forbiddenKey): void
    {
        if ($submitted === []) {
            throw new InvalidArgumentException(__($requiredKey));
        }

        if (array_diff($submitted, $allowed) !== []) {
            throw new InvalidArgumentException(__($forbiddenKey));
        }
    }

    /**
     * @param  iterable<int|string, mixed>  $ids
     * @return list<int>
     */
    private static function toIntList(iterable $ids): array
    {
        $result = [];

        foreach ($ids as $id) {
            $result[] = (int) $id;
        }

        return $result;
    }

    /**
     * @param  iterable<int|string, mixed>  $ids
     * @return list<int>
     */
    private static function normalizedIds(iterable $ids): array
    {
        $values = array_values(array_unique(self::toIntList($ids)));
        sort($values);

        return $values;
    }

    private static function sharesAnySite(User $actor, User $target): bool
    {
        $ownSites = $actor->sites()->pluck('sites.id')->all();

        return $ownSites !== [] && $target->sites()->whereIn('sites.id', $ownSites)->exists();
    }
}
