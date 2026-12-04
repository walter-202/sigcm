<?php

declare(strict_types=1);

namespace App\Filament\Resources\Roles\Pages;

use App\Filament\Resources\Roles\RoleResource;
use App\Support\Shield\RolePermissionTemplates;
use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\EditRole as ShieldEditRole;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;

/**
 * Edición de un rol con plantillas por rol (P1-N).
 *
 * La tabla de permisos de Shield es larga: la plantilla marca el conjunto que
 * siembra `RolesAndPermissionsSeeder` y la persona revisa antes de guardar. No
 * desmarca permisos existentes; solo añade los de la plantilla.
 */
class EditRole extends ShieldEditRole
{
    protected static string $resource = RoleResource::class;

    /**
     * Título y migas con el nombre en español («Editar Administrador de sede»),
     * no con el identificador técnico `admin_sede`.
     */
    public function getTitle(): string
    {
        return __('roles.edit_title', ['label' => RoleResource::roleLabel($this->roleName())]);
    }

    public function getBreadcrumb(): string
    {
        return RoleResource::roleLabel($this->roleName());
    }

    /**
     * El guard siempre es `web`: se oculta el campo del formulario de Shield.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['guard_name'] = 'web';

        return $data;
    }

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('aplicarPlantilla')
                ->label(__('roles.templates.label'))
                ->icon(Heroicon::OutlinedRectangleStack)
                ->color('gray')
                ->visible(fn (): bool => auth()->user()?->can('Update:Role') ?? false)
                ->schema([
                    Select::make('template')
                        ->label(__('roles.templates.label'))
                        ->options(RolePermissionTemplates::options())
                        ->helperText(__('roles.templates.help'))
                        ->required(),
                ])
                ->action(function (array $data): void {
                    $permissions = RolePermissionTemplates::permissionsFor((string) ($data['template'] ?? ''));

                    if ($permissions === []) {
                        return;
                    }

                    foreach ($this->permissionStateByField($permissions) as $field => $checked) {
                        $current = (array) ($this->data[$field] ?? []);
                        $this->data[$field] = array_values(array_unique([...$current, ...$checked]));
                    }

                    Notification::make()
                        ->title(__('roles.templates.applied'))
                        ->success()
                        ->send();
                }),
            ...parent::getHeaderActions(),
        ];
    }

    /**
     * Role name of the record being edited/seen.
     */
    private function roleName(): string
    {
        $name = $this->getRecord()->getAttribute('name');

        return is_string($name) ? $name : '';
    }

    /**
     * Agrupa los permisos de la plantilla por el campo de checkbox list de Shield.
     *
     * Shield nombra cada lista con el FQCN del recurso; páginas, widgets y
     * permisos personalizados usan sus propias listas.
     *
     * @param  list<string>  $permissions
     * @return array<string, list<string>>
     */
    private function permissionStateByField(array $permissions): array
    {
        $state = [];

        foreach (FilamentShield::getResources() as $entity) {
            /** @var list<string> $entityPermissions */
            $entityPermissions = [];

            foreach ((array) $entity['permissions'] as $permissionGroup) {
                foreach ((array) $permissionGroup as $permission) {
                    if (is_string($permission)) {
                        $entityPermissions[] = $permission;
                    }
                }
            }

            /** @var list<string> $resourcePermissions */
            $resourcePermissions = array_values(array_intersect($permissions, $entityPermissions));

            if ($resourcePermissions !== []) {
                $state[(string) $entity['resourceFqcn']] = $resourcePermissions;
            }
        }

        /** @var list<string> $pageOptions */
        $pageOptions = array_values(array_filter(
            array_keys(RoleResource::getPageOptions()),
            static fn (mixed $key): bool => is_string($key),
        ));

        $pagePermissions = array_values(array_intersect($permissions, $pageOptions));

        if ($pagePermissions !== []) {
            $state['pages_tab'] = $pagePermissions;
        }

        /** @var list<string> $widgetOptions */
        $widgetOptions = array_values(array_filter(
            array_keys(RoleResource::getWidgetOptions()),
            static fn (mixed $key): bool => is_string($key),
        ));

        $widgetPermissions = array_values(array_intersect($permissions, $widgetOptions));

        if ($widgetPermissions !== []) {
            $state['widgets_tab'] = $widgetPermissions;
        }

        $customPermissions = array_values(array_intersect(
            $permissions,
            array_keys(FilamentShield::getCustomPermissions(RoleResource::shield()->hasLocalizedPermissionLabels())),
        ));

        if ($customPermissions !== []) {
            $state['custom_permissions_tab'] = $customPermissions;
        }

        return $state;
    }
}
