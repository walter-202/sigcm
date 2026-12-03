<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Permisos Shield de las pantallas de cobros (SIG-COB-50).
 *
 * Credenciales: administración de secretos, solo `super_admin` por defecto.
 * Avisos: lectura para quien ya ve cobros en la sede.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const array CREDENTIAL_PERMISSIONS = [
        'ViewAny:CobrosCredential',
        'Update:CobrosCredential',
        'Delete:CobrosCredential',
        'Test:CobrosCredential',
    ];

    /** @var list<string> */
    private const array NOTICE_PERMISSIONS = [
        'ViewAny:CobrosNotice',
        'View:CobrosNotice',
    ];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([...self::CREDENTIAL_PERMISSIONS, ...self::NOTICE_PERMISSIONS] as $name) {
            Permission::findOrCreate($name, 'web');
        }

        $this->give('super_admin', [...self::CREDENTIAL_PERMISSIONS, ...self::NOTICE_PERMISSIONS]);
        $this->give('recepcion', self::NOTICE_PERMISSIONS);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Permission::query()
            ->whereIn('name', [...self::CREDENTIAL_PERMISSIONS, ...self::NOTICE_PERMISSIONS])
            ->where('guard_name', 'web')
            ->delete();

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

        foreach ($permissions as $permission) {
            $role->givePermissionTo($permission);
        }
    }
};
