<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Permisos nativos de Filament Shield para los espacios operativos por rol:
 * - `View:RecepcionHoy` reemplaza la comprobación de roles fijos en Mostrador de hoy (#19).
 * - `View:MedicoHoyWidget` reemplaza la comprobación de rol fijo en Escritorio del médico (#22).
 */
return new class extends Migration
{
    private const string RECEPCION_HOY_PERMISSION = 'View:RecepcionHoy';

    private const string MEDICO_WIDGET_PERMISSION = 'View:MedicoHoyWidget';

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Permission::findOrCreate(self::RECEPCION_HOY_PERMISSION, 'web');
        Permission::findOrCreate(self::MEDICO_WIDGET_PERMISSION, 'web');

        $this->give('super_admin', [self::RECEPCION_HOY_PERMISSION, self::MEDICO_WIDGET_PERMISSION]);
        $this->give('recepcion', [self::RECEPCION_HOY_PERMISSION]);
        $this->give('admin_sede', [self::RECEPCION_HOY_PERMISSION]);
        $this->give('medico', [self::MEDICO_WIDGET_PERMISSION]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Permission::query()
            ->whereIn('name', [self::RECEPCION_HOY_PERMISSION, self::MEDICO_WIDGET_PERMISSION])
            ->where('guard_name', 'web')
            ->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * @param  list<string>  $permissions
     */
    private function give(string $roleName, array $permissions): void
    {
        $role = Role::query()
            ->where('name', $roleName)
            ->where('guard_name', 'web')
            ->first();

        if ($role === null) {
            return;
        }

        foreach ($permissions as $permission) {
            $role->givePermissionTo($permission);
        }
    }
};
