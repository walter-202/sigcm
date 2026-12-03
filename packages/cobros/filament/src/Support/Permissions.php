<?php

declare(strict_types=1);

namespace Walter\Cobros\Filament\Support;

use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Permisos de las pantallas de cobros.
 *
 * Se comprueban con `can()` (Shield/Spatie) y no con `hasRole()`: así el
 * permiso se puede conceder a cualquier rol sin tocar código. `super_admin`
 * pasa siempre por el `Gate::before` de la app.
 *
 * Los nombres salen de `config('cobros-filament.permissions')` y se registran
 * con la migración `2026_12_04_000006_add_cobros_filament_permissions`.
 */
final class Permissions
{
    /**
     * ¿Puede ver el listado de credenciales (todas las sedes que administra)?
     */
    public static function viewCredentials(?AuthUser $user): bool
    {
        return $user !== null && $user->can(self::name('viewAny'));
    }

    /**
     * ¿Puede crear o rotar la credencial de una sede?
     */
    public static function updateCredentials(?AuthUser $user): bool
    {
        return $user !== null && $user->can(self::name('update'));
    }

    /**
     * ¿Puede eliminar una credencial?
     */
    public static function deleteCredentials(?AuthUser $user): bool
    {
        return $user !== null && $user->can(self::name('delete'));
    }

    /**
     * ¿Puede ejecutar «Probar conexión» (llama al banco)?
     */
    public static function testCredentials(?AuthUser $user): bool
    {
        return $user !== null && $user->can(self::name('test'));
    }

    /**
     * ¿Puede iniciar un cobro con QR?
     *
     * El permiso de cobro es el del cobro (`Create:Payment`), el mismo que usa
     * la app para registrar pagos; aquí solo se exige, no se duplica.
     */
    public static function chargeWithQr(?AuthUser $user): bool
    {
        return $user !== null && $user->can('Create:Payment');
    }

    /**
     * ¿Puede ver los avisos recibidos?
     */
    public static function viewNotices(?AuthUser $user): bool
    {
        return $user !== null && $user->can(self::name('viewAnyNotice'));
    }

    public static function viewNotice(?AuthUser $user): bool
    {
        return $user !== null && $user->can(self::name('viewNotice'));
    }

    /**
     * Nombre real del permiso a partir de su clave de configuración.
     */
    public static function name(string $key): string
    {
        /** @var array<string, string> $permissions */
        $permissions = (array) config('cobros-filament.permissions', []);

        return (string) ($permissions[$key] ?? $key);
    }
}
