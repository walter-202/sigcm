<?php

declare(strict_types=1);

namespace App\Filament\Resources\Roles;

use App\Enums\RoleLabel;
use App\Filament\Resources\Roles\Pages\CreateRole;
use App\Filament\Resources\Roles\Pages\EditRole;
use App\Filament\Resources\Roles\Pages\ListRoles;
use App\Filament\Resources\Roles\Pages\ViewRole;
use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Resources\Roles\RoleResource as ShieldRoleResource;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\PageRegistration;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Override;

/**
 * Administración de roles sobre el recurso de Shield.
 *
 * Shield muestra ruido técnico que a quien administra la clínica no le dice
 * nada: el guard (siempre `web`), la ruta `App\Models\X` bajo cada entidad y el
 * nombre técnico del rol. Aquí se reescriben formulario y tabla para dejar solo
 * el nombre del rol en español, sus permisos agrupados por recurso y la
 * plantilla por rol.
 */
class RoleResource extends ShieldRoleResource
{
    /**
     * Nombre legible del rol: «Recepción», «Médico», «Administrador de sede».
     */
    public static function roleLabel(string $role): string
    {
        return RoleLabel::labelFor($role);
    }

    /**
     * Formulario propio: mismo contenido que el de Shield, sin guard y sin rutas
     * de modelo, con los permisos agrupados por recurso.
     */
    #[Override]
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Grid::make()
                    ->schema([
                        Section::make()
                            ->schema([
                                TextInput::make('name')
                                    ->label(__('filament-shield::filament-shield.field.name'))
                                    ->required()
                                    ->maxLength(255),
                            ])
                            ->columns(2)
                            ->columnSpanFull(),
                    ])
                    ->columnSpanFull(),
                Tabs::make('Permisos')
                    ->contained()
                    ->tabs([
                        self::resourcePermissionsTab(),
                        self::pagePermissionsTab(),
                        self::widgetPermissionsTab(),
                        self::customPermissionsTab(),
                    ])
                    ->columnSpan('full'),
            ]);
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

    /**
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

    /**
     * Permisos por recurso, en secciones con el nombre del recurso (sin ruta).
     */
    private static function resourcePermissionsTab(): Tab
    {
        $sections = [];

        foreach (FilamentShield::getResources() as $entity) {
            $label = FilamentShield::getLocalizedResourceLabel((string) $entity['resourceFqcn']);

            $sections[] = Section::make($label)
                ->compact()
                ->schema([
                    CheckboxList::make((string) $entity['resourceFqcn'])
                        ->hiddenLabel()
                        ->options(fn (): array => self::resourcePermissionOptions($entity))
                        ->columns(3)
                        ->searchable(false),
                ])
                ->columnSpan(static::shield()->getSectionColumnSpan())
                ->collapsible();
        }

        return Tab::make('resources')
            ->label(__('filament-shield::filament-shield.resources'))
            ->badge(count($sections))
            ->schema($sections)
            ->columns(static::shield()->getGridColumns());
    }

    /**
     * @param  array<string, mixed>  $entity
     * @return array<string, string>
     */
    private static function resourcePermissionOptions(array $entity): array
    {
        /** @var array<string, string> $options */
        $options = FilamentShield::getResourcePermissionsWithLabels((string) $entity['resourceFqcn']);

        return $options;
    }

    private static function pagePermissionsTab(): Tab
    {
        return Tab::make('pages')
            ->label(__('filament-shield::filament-shield.pages'))
            ->visible(fn (): bool => static::getPageOptions() !== [])
            ->schema([
                CheckboxList::make('pages_tab')
                    ->hiddenLabel()
                    ->options(fn (): array => static::getPageOptions())
                    ->columns(3),
            ]);
    }

    private static function widgetPermissionsTab(): Tab
    {
        return Tab::make('widgets')
            ->label(__('filament-shield::filament-shield.widgets'))
            ->visible(fn (): bool => static::getWidgetOptions() !== [])
            ->schema([
                CheckboxList::make('widgets_tab')
                    ->hiddenLabel()
                    ->options(fn (): array => static::getWidgetOptions())
                    ->columns(3),
            ]);
    }

    private static function customPermissionsTab(): Tab
    {
        return Tab::make('custom_permissions')
            ->label(__('filament-shield::filament-shield.custom'))
            ->visible(fn (): bool => FilamentShield::getCustomPermissions(static::shield()->hasLocalizedPermissionLabels()) !== [])
            ->schema([
                CheckboxList::make('custom_permissions_tab')
                    ->hiddenLabel()
                    ->options(fn (): array => FilamentShield::getCustomPermissions(static::shield()->hasLocalizedPermissionLabels()))
                    ->columns(3),
            ]);
    }
}
