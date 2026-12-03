<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Permisos Shield del catálogo de servicios (#37).
 *
 * `super_admin` administra; `medico` y `recepcion` solo consultan. Se crea por
 * migración porque el seeder central es de otro carril y se reescribe.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const array PERMISSIONS = [
        'ViewAny:Service',
        'View:Service',
        'Create:Service',
        'Update:Service',
        'Delete:Service',
        'ViewAny:ServicePrice',
        'View:ServicePrice',
        'Create:ServicePrice',
        'Update:ServicePrice',
        'Delete:ServicePrice',
    ];

    /** @var list<string> */
    private const array VIEW_ONLY = [
        'ViewAny:Service',
        'View:Service',
        'ViewAny:ServicePrice',
        'View:ServicePrice',
    ];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (self::PERMISSIONS as $name) {
            Permission::findOrCreate($name, 'web');
        }

        $this->give('super_admin', self::PERMISSIONS);
        $this->give('medico', self::VIEW_ONLY);
        $this->give('recepcion', self::VIEW_ONLY);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Permission::query()->whereIn('name', self::PERMISSIONS)->where('guard_name', 'web')->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * @param  list<string>  $permissions
     */
    private function give(string $roleName, array $permissions): void
    {
        $role = Role::query()->where('name', $roleName)->where('guard_name', 'web')->first();

        if ($role === null) {
            return;
        }

        foreach ($permissions as $name) {
            $permission = Permission::query()->where('name', $name)->where('guard_name', 'web')->first();

            if ($permission !== null && ! $role->hasPermissionTo($permission)) {
                $role->givePermissionTo($permission);
            }
        }
    }
};
