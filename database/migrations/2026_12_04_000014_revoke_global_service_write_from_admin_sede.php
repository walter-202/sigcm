<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Alinea el rol `admin_sede` con `ServicePolicy` (#111): el catálogo global de
 * servicios es administrado mediante permisos Shield (`super_admin`), mientras
 * `admin_sede` consulta servicios y administra precios de su propia sede.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const array GLOBAL_WRITE_PERMISSIONS = [
        'Create:Service',
        'Update:Service',
        'Delete:Service',
    ];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $role = Role::query()
            ->where('name', 'admin_sede')
            ->where('guard_name', 'web')
            ->first();

        if ($role !== null) {
            foreach (self::GLOBAL_WRITE_PERMISSIONS as $permissionName) {
                $permission = Permission::query()
                    ->where('name', $permissionName)
                    ->where('guard_name', 'web')
                    ->first();

                if ($permission !== null) {
                    $role->revokePermissionTo($permission);
                }
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $role = Role::query()
            ->where('name', 'admin_sede')
            ->where('guard_name', 'web')
            ->first();

        if ($role !== null) {
            foreach (self::GLOBAL_WRITE_PERMISSIONS as $permissionName) {
                $permission = Permission::findOrCreate($permissionName, 'web');
                $role->givePermissionTo($permission);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
