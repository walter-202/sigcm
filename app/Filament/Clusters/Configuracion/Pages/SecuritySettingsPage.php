<?php

declare(strict_types=1);

namespace App\Filament\Clusters\Configuracion\Pages;

use App\Filament\Clusters\Configuracion\ConfiguracionCluster;
use App\Providers\Filament\AdminPanelProvider;
use App\Settings\SecuritySettings;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\SettingsPage;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Spatie\Permission\Models\Role;
use UnitEnum;

/**
 * Ajustes de seguridad y firma (#35).
 */
class SecuritySettingsPage extends SettingsPage
{
    protected static string $settings = SecuritySettings::class;

    protected static ?string $cluster = ConfiguracionCluster::class;

    protected static ?int $navigationSort = 2;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    public function getTitle(): string
    {
        return __('ajustes.security.title');
    }

    public function getSubheading(): ?string
    {
        return __('ajustes.security.subtitle');
    }

    public static function getNavigationLabel(): string
    {
        return __('ajustes.security.nav');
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
                Section::make(__('ajustes.security.section'))
                    ->schema([
                        Select::make('mfa_required_roles')
                            ->label(__('ajustes.security.mfa_required_roles'))
                            ->multiple()
                            ->options(fn (): array => Role::query()
                                ->orderBy('name')
                                ->pluck('name')
                                ->mapWithKeys(static fn (string $name): array => [$name => AdminPanelProvider::roleLabel($name)])
                                ->all())
                            ->required(),
                        Toggle::make('allow_mfa_deferral')
                            ->label(__('ajustes.security.allow_mfa_deferral'))
                            ->helperText(__('ajustes.security.allow_mfa_deferral_help')),
                        Toggle::make('require_password_on_sign')
                            ->label(__('ajustes.security.require_password_on_sign')),
                        TextInput::make('signature_password_grace_minutes')
                            ->label(__('ajustes.security.signature_password_grace_minutes'))
                            ->numeric()
                            ->minValue(0)
                            ->required(),
                    ])
                    ->columns(2),
            ]);
    }
}
