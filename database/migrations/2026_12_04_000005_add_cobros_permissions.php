<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Permisos Shield de cobros, pagos y caja (#38–#40).
 *
 * Recepción abre y cierra caja y registra pagos; administración ve todo.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const array PERMISSIONS = [
        'ViewAny:Charge', 'View:Charge',
        'Create:Payment', 'View:Payment', 'Update:Payment',
        'ViewAny:CashSession', 'View:CashSession', 'Create:CashSession', 'Update:CashSession',
        'ViewAny:CobrosReport',
    ];

    /** @var list<string> */
    private const array RECEPCION = [
        'ViewAny:Charge', 'View:Charge',
        'Create:Payment', 'View:Payment', 'Update:Payment',
        'ViewAny:CashSession', 'View:CashSession', 'Create:CashSession', 'Update:CashSession',
    ];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (self::PERMISSIONS as $name) {
            Permission::findOrCreate($name, 'web');
        }

        $this->give('super_admin', self::PERMISSIONS);
        $this->give('recepcion', self::RECEPCION);
        // El médico ve cobros de sus consultas, pero no abre caja ni registra pagos.
        $this->give('medico', ['ViewAny:Charge', 'View:Charge']);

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
