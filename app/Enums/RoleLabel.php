<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Etiquetas legibles de los roles de SIGCM.
 *
 * El nombre técnico (`medico`, `recepcion`, `super_admin`) es el que usan
 * Shield y las policies; esta enum solo resuelve cómo se muestran en pantalla.
 */
enum RoleLabel: string implements HasLabel
{
    case SuperAdmin = 'super_admin';
    case Medico = 'medico';
    case Recepcion = 'recepcion';
    case AdminSede = 'admin_sede';

    public function getLabel(): string
    {
        return __("enums.role.{$this->value}");
    }

    /**
     * Etiqueta de un rol por su nombre técnico; si no está mapeado se devuelve
     * el nombre tal cual para no ocultar roles personalizados.
     */
    public static function labelFor(?string $name): string
    {
        if ($name === null || $name === '') {
            return '-';
        }

        return self::tryFrom($name)?->getLabel() ?? $name;
    }
}
