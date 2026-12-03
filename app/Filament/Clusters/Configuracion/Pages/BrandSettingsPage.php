<?php

declare(strict_types=1);

namespace App\Filament\Clusters\Configuracion\Pages;

use App\Filament\Clusters\Configuracion\ConfiguracionCluster;
use App\Settings\BrandSettings;
use BackedEnum;
use Filament\Forms\Components\TextInput;
use Filament\Pages\SettingsPage;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

/**
 * Marca del panel (#35, decisión D10).
 */
class BrandSettingsPage extends SettingsPage
{
    protected static string $settings = BrandSettings::class;

    protected static ?string $cluster = ConfiguracionCluster::class;

    protected static ?int $navigationSort = 4;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPaintBrush;

    public function getTitle(): string
    {
        return __('ajustes.brand.title');
    }

    public function getSubheading(): ?string
    {
        return __('ajustes.brand.subtitle');
    }

    public static function getNavigationLabel(): string
    {
        return __('ajustes.brand.nav');
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return ConfiguracionCluster::getNavigationGroup();
    }

    public static function canAccess(): bool
    {
        return Auth::user()?->can(ConfiguracionCluster::PERMISSION) ?? false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('ajustes.brand.section'))
                    ->schema([
                        TextInput::make('name')
                            ->label(__('ajustes.brand.name'))
                            ->required()
                            ->maxLength(120),
                        TextInput::make('logo_path')
                            ->label(__('ajustes.brand.logo_path'))
                            ->helperText(__('ajustes.brand.path_help'))
                            ->maxLength(255),
                        TextInput::make('favicon_path')
                            ->label(__('ajustes.brand.favicon_path'))
                            ->helperText(__('ajustes.brand.path_help'))
                            ->maxLength(255),
                        TextInput::make('primary_color')
                            ->label(__('ajustes.brand.primary_color'))
                            ->helperText(__('ajustes.brand.primary_color_help'))
                            ->regex('/^#[0-9a-fA-F]{6}$/')
                            ->required(),
                    ])
                    ->columns(2),
            ]);
    }
}
