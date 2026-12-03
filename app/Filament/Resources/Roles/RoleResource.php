<?php

declare(strict_types=1);

namespace App\Filament\Resources\Roles;

use App\Enums\RoleLabel;
use App\Filament\Resources\Roles\Pages\CreateRole;
use App\Filament\Resources\Roles\Pages\EditRole;
use App\Filament\Resources\Roles\Pages\ListRoles;
use App\Filament\Resources\Roles\Pages\ViewRole;
use BezhanSalleh\FilamentShield\Resources\Roles\RoleResource as ShieldRoleResource;
use Filament\Resources\Pages\PageRegistration;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Override;

/**
 * Administración de roles sobre el recurso de Shield.
 *
 * Se publica aquí para quitar de la pantalla lo que es ruido para quien
 * administra la clínica: la columna «Guard» (siempre `web`) y la ruta del modelo
 * (`App\Models\X`), que Shield pinta bajo cada entidad. Los permisos siguen
 * agrupados por recurso y con sus etiquetas en español.
 */
class RoleResource extends ShieldRoleResource
{
    /**
     * Nombre legible del rol: «Recepción», «Médico», «Administrador de sede».
     *
     * Shield pinta `Str::headline($name)`, así que se reemplaza por el enum para
     * no mostrar «Admin Sede» o «Super Admin» en la tabla.
     */
    public static function roleLabel(string $role): string
    {
        return RoleLabel::labelFor($role);
    }

    /**
     * Páginas del recurso con nuestras páginas de edición (plantillas por rol).
     *
     * @return array<string, PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListRoles::route('/'),
            'create' => CreateRole::route('/create'),
            'view' => ViewRole::route('/{record}'),
            'edit' => EditRole::route('/{record}/edit'),
        ];
    }

    #[Override]
    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->weight(FontWeight::Medium)
                    ->label(__('filament-shield::filament-shield.column.name'))
                    ->formatStateUsing(fn (string $state): string => self::roleLabel($state))
                    ->searchable(),
                TextColumn::make('permissions_count')
                    ->badge()
                    ->label(__('filament-shield::filament-shield.column.permissions'))
                    ->counts('permissions')
                    ->color('primary'),
                TextColumn::make('updated_at')
                    ->label(__('filament-shield::filament-shield.column.updated_at'))
                    ->dateTime(),
            ])
            ->defaultSort('name');
    }
}
