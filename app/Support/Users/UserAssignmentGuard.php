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
 * Un `admin_sede` administra su sede, no la clínica: sin estas reglas podía
 * editarse a sí mismo a `super_admin`, dar ese rol a recepción, mover usuarios a
 * otra sede o desactivar su propia cuenta (escalada de privilegios reportada en
 * la ronda 1 de QA).
 *
 * La regla vive en un solo lugar y la usan:
 * - las páginas de alta y edición, antes de guardar (validación en servidor);
 * - `UserPolicy`, para que la pantalla no ofrezca lo que el servidor rechaza.
 *
 * Todo lo que llega del formulario se trata como no confiable: un `set()` de
 * Livewire puede publicar cualquier rol o sede aunque el `<select>` no lo muestre.
 */
final class UserAssignmentGuard
{
    /**
     * Roles que un administrador de sede puede conceder o quitar.
     *
     * Deja fuera `super_admin` (administración global) y `admin_sede` (no debe
     * fabricar pares: la sede la administra quien ya está designado, o el
     * superadministrador).
     *
     * @var list<string>
     */
    public const array ADMIN_SEDE_GRANTABLE_ROLES = [
        RolesAndPermissionsSeeder::RECEPCION_ROLE,
        RolesAndPermissionsSeeder::MEDICO_ROLE,
    ];

    /**
     * ¿El actor administra globalmente la clínica?
     */
    public static function isSuperAdmin(?User $actor): bool
    {
        return $actor instanceof User && $actor->hasRole(RolesAndPermissionsSeeder::SUPER_ADMIN_ROLE);
    }

    /**
     * ¿El actor administra cuentas de su sede?
     */
    public static function isSiteAdmin(?User $actor): bool
    {
        return $actor instanceof User
            && $actor->hasRole(RolesAndPermissionsSeeder::ADMIN_SEDE_ROLE)
            && ! self::isSuperAdmin($actor);
    }

    /**
     * ¿El actor puede tocar la cuenta indicada (sin mirar el payload)?
     *
     * Un administrador de sede puede abrir su propia ficha (nombre, contraseña),
     * pero sus roles, sedes y estado no cambian: eso lo valida `assertPayload`.
     */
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

        // En el alta todavía no hay cuenta objetivo.
        if ($target === null) {
            return true;
        }

        // Su propia cuenta: puede editarse el nombre o la contraseña, no las
        // asignaciones (lo comprueba `assertPayload`).
        if ((int) $actor->getKey() === (int) $target->getKey()) {
            return true;
        }

        // No se toca una cuenta con el rol global.
        if ($target->hasRole(RolesAndPermissionsSeeder::SUPER_ADMIN_ROLE)) {
            return false;
        }

        return self::sharesAnySite($actor, $target);
    }

    /**
     * Roles que el actor puede ver en el selector.
     *
     * @return list<string>
     */
    public static function assignableRoleNames(?User $actor): array
    {
        if (self::isSuperAdmin($actor)) {
            return Role::query()->orderBy('name')->pluck('name')->all();
        }

        if (self::isSiteAdmin($actor)) {
            return self::ADMIN_SEDE_GRANTABLE_ROLES;
        }

        return [];
    }

    /**
     * Sedes que el actor puede asignar.
     *
     * @return list<int>
     */
    public static function assignableSiteIds(?User $actor): array
    {
        if (! $actor instanceof User) {
            return [];
        }

        if (self::isSuperAdmin($actor)) {
            return Site::query()->orderBy('name')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        }

        if (! self::isSiteAdmin($actor)) {
            return [];
        }

        return $actor->sites()->orderBy('name')->pluck('sites.id')->map(fn (mixed $id): int => (int) $id)->all();
    }

    /**
     * Valida el payload completo de alta o edición.
     *
     * @param  list<int|string>  $roleIds  ids de rol enviados por el formulario
     * @param  list<int|string>  $siteIds  ids de sede enviados por el formulario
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

        // Su propia cuenta: puede cambiar nombre o contraseña, pero no sus
        // roles, sus sedes ni el estado (podría ascenderse o dejar la sede sin
        // administrador).
        if ($target instanceof User && (int) $actor->getKey() === (int) $target->getKey()) {
            $currentRoles = $target->roles()->pluck('roles.id')->map(fn (mixed $id): int => (int) $id)->sort()->values()->all();
            $submittedRoles = collect($roleIds)->map(fn (mixed $id): int => (int) $id)->sort()->values()->all();

            if ($currentRoles !== $submittedRoles) {
                throw new InvalidArgumentException(__('sigcm.users.errors.self_edit_not_allowed'));
            }

            $currentSites = $target->sites()->pluck('sites.id')->map(fn (mixed $id): int => (int) $id)->sort()->values()->all();
            $submittedSites = collect($siteIds)->map(fn (mixed $id): int => (int) $id)->sort()->values()->all();

            if ($currentSites !== $submittedSites) {
                throw new InvalidArgumentException(__('sigcm.users.errors.self_edit_not_allowed'));
            }

            if ($isActive !== (bool) $target->getAttribute('is_active')) {
                throw new InvalidArgumentException(__('sigcm.users.errors.deactivate_not_allowed'));
            }

            return;
        }

        self::assertRolesAllowed($actor, $roleIds);
        self::assertSitesAllowed($actor, $siteIds);
        self::assertCanSetActive($isActive);
    }

    /**
     * Todos los roles enviados deben estar en el conjunto asignable.
     *
     * @param  list<int|string>  $roleIds
     *
     * @throws InvalidArgumentException
     */
    public static function assertRolesAllowed(?User $actor, array $roleIds): void
    {
        $allowedIds = Role::query()
            ->whereIn('name', self::assignableRoleNames($actor))
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $submitted = array_map(static fn (mixed $id): int => (int) $id, $roleIds);

        if ($submitted === []) {
            throw new InvalidArgumentException(__('sigcm.users.errors.role_required'));
        }

        $forbidden = array_diff($submitted, $allowedIds);

        if ($forbidden !== []) {
            throw new InvalidArgumentException(__('sigcm.users.errors.role_not_allowed'));
        }
    }

    /**
     * Todas las sedes enviadas deben ser del actor, y no puede dejar la cuenta
     * sin sede (un usuario sin sede no opera y no puede quedar huérfano).
     *
     * @param  list<int|string>  $siteIds
     *
     * @throws InvalidArgumentException
     */
    public static function assertSitesAllowed(?User $actor, array $siteIds): void
    {
        $submitted = array_values(array_unique(array_map(static fn (mixed $id): int => (int) $id, $siteIds)));

        if ($submitted === []) {
            throw new InvalidArgumentException(__('sigcm.users.errors.site_required'));
        }

        $allowed = self::assignableSiteIds($actor);
        $forbidden = array_diff($submitted, $allowed);

        if ($forbidden !== []) {
            throw new InvalidArgumentException(__('sigcm.users.errors.site_not_allowed'));
        }
    }

    /**
     * Un administrador de sede no cambia el estado de las cuentas: desactivar
     * a un compañero o a sí mismo deja la operación sin personal.
     *
     * @throws InvalidArgumentException
     */
    public static function assertCanSetActive(bool $isActive): void
    {
        if (! $isActive) {
            throw new InvalidArgumentException(__('sigcm.users.errors.deactivate_not_allowed'));
        }
    }

    /**
     * Valida la sede de un precio (o de cualquier registro con `site_id`).
     *
     * El superadministrador puede dejar el precio global (sin sede); un
     * administrador de sede solo puede publicar precios de su propia sede.
     *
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

    private static function sharesAnySite(User $actor, User $target): bool
    {
        $ownSites = $actor->sites()->pluck('sites.id')->all();

        return $ownSites !== []
            && $target->sites()->whereIn('sites.id', $ownSites)->exists();
    }
}
