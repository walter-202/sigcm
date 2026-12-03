<?php

declare(strict_types=1);

namespace App\Support\Shield;

use Database\Seeders\RolesAndPermissionsSeeder;

/**
 * Plantillas de permisos por rol para la pantalla de roles de Shield.
 *
 * La tabla de permisos de Shield es larga y en orden alfabético de recurso:
 * quien administra la clínica no debería tener que reconstruir de memoria qué
 * lleva «Recepción». La plantilla aplica el mismo conjunto que siembra
 * `RolesAndPermissionsSeeder`, que es la fuente de verdad de la matriz.
 *
 * @return array<string, list<string>> etiqueta visible => permisos
 */
final class RolePermissionTemplates
{
    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            'recepcion' => __('roles.templates.recepcion'),
            'medico' => __('roles.templates.medico'),
            'admin_sede' => __('roles.templates.admin_sede'),
        ];
    }

    /**
     * Permisos de la plantilla indicada, o [] si no existe.
     *
     * @return list<string>
     */
    public static function permissionsFor(string $template): array
    {
        return match ($template) {
            'recepcion' => RolesAndPermissionsSeeder::RECEPCION_PERMISSIONS,
            'medico' => RolesAndPermissionsSeeder::MEDICO_PERMISSIONS,
            'admin_sede' => RolesAndPermissionsSeeder::ADMIN_SEDE_PERMISSIONS,
            default => [],
        };
    }
}
