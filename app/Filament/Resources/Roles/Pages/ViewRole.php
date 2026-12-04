<?php

declare(strict_types=1);

namespace App\Filament\Resources\Roles\Pages;

use App\Filament\Resources\Roles\RoleResource;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\ViewRole as ShieldViewRole;
use Filament\Actions\EditAction;
use Override;

/**
 * Detalle de un rol sin ruido técnico (P1-N ronda 1).
 *
 * El nombre visible es el del enum en español, no `admin_sede`; el guard no se
 * muestra y los permisos llevan la etiqueta del recurso, sin la ruta
 * `App\Filament\...` bajo cada bloque.
 */
class ViewRole extends ShieldViewRole
{
    protected static string $resource = RoleResource::class;

    public function getTitle(): string
    {
        return __('roles.view_title', ['label' => RoleResource::roleLabel($this->roleName())]);
    }

    public function getHeading(): string
    {
        return RoleResource::roleLabel($this->roleName());
    }

    /**
     * @return array<int, EditAction>
     */
    protected function getActions(): array
    {
        return [
            EditAction::make(),
        ];
    }

    /**
     * Shield no ofrece un hook de vista; el formulario es el mismo componente,
     * así que se ocultan las rutas de modelo y el guard por CSS del panel no
     * aplica. Se reescribe el estado del rol en el breadcrumb con su etiqueta.
     */
    #[Override]
    public function getBreadcrumb(): string
    {
        return RoleResource::roleLabel($this->roleName());
    }

    private function roleName(): string
    {
        $name = $this->getRecord()->getAttribute('name');

        return is_string($name) ? $name : '';
    }
}
