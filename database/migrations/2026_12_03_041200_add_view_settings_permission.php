<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Permiso Shield `View:Settings` para el clúster Configuración (#35).
 *
 * Se crea aquí y no en `RolesAndPermissionsSeeder` porque los seeders son de
 * otro carril; la migración es no destructiva e idempotente y solo lo asigna a
 * `super_admin`.
 */
return new class extends Migration
{
    private const string PERMISSION = 'View:Settings';

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permission = Permission::findOrCreate(self::PERMISSION, 'web');

        $superAdmin = Role::query()->where('name', 'super_admin')->where('guard_name', 'web')->first();

        if ($superAdmin !== null && ! $superAdmin->hasPermissionTo($permission)) {
            $superAdmin->givePermissionTo($permission);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Permission::query()
            ->where('name', self::PERMISSION)
            ->where('guard_name', 'web')
            ->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
