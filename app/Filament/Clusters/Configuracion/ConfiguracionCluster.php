<?php

declare(strict_types=1);

namespace App\Filament\Clusters\Configuracion;

use App\Enums\NavigationGroup;
use BackedEnum;
use Filament\Clusters\Cluster;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

/**
 * Clúster «Configuración» (#35): agrupa las páginas de ajustes del sistema.
 *
 * Solo entra `super_admin` (permiso Shield `View:Settings`), que es también el
 * permiso que exige cada SettingsPage.
 */
class ConfiguracionCluster extends Cluster
{
    public const string PERMISSION = 'View:Settings';

    protected static ?string $slug = 'configuracion';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static ?int $navigationSort = 90;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return NavigationGroup::Security;
    }

    public static function getNavigationLabel(): string
    {
        return __('ajustes.nav.cluster');
    }

    public static function getClusterBreadcrumb(): ?string
    {
        return __('ajustes.nav.cluster');
    }

    public static function canAccess(): bool
    {
        return Auth::user()?->can(self::PERMISSION) ?? false;
    }
}
