<?php

declare(strict_types=1);

namespace App\Filament\Resources\Sites;

use App\Enums\NavigationGroup;
use App\Filament\Resources\Sites\Pages\CreateSite;
use App\Filament\Resources\Sites\Pages\EditSite;
use App\Filament\Resources\Sites\Pages\ListSites;
use App\Filament\Resources\Sites\Schemas\SiteForm;
use App\Filament\Resources\Sites\Tables\SitesTable;
use App\Models\Site;
use App\Support\Sites\CurrentSite;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

/**
 * Sedes de la clínica (#36). El catálogo respeta las asignaciones del usuario.
 *
 * La sede no es tenencia de Filament: hay un solo panel. Aquí se administra el
 * catálogo y se asignan usuarios y médicos a cada sede.
 *
 * @extends resource<Site>
 */
class SiteResource extends Resource
{
    protected static ?string $model = Site::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'name';

    /** @return Builder<Site> */
    public static function getEloquentQuery(): Builder
    {
        $sites = app(CurrentSite::class)->availableFor(Auth::user());

        return parent::getEloquentQuery()->whereKey($sites->pluck('id')->all());
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return NavigationGroup::Security;
    }

    public static function getNavigationLabel(): string
    {
        return __('sedes.nav');
    }

    public static function getModelLabel(): string
    {
        return __('sedes.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('sedes.title');
    }

    public static function getBreadcrumb(): string
    {
        return __('sedes.title');
    }

    public static function form(Schema $schema): Schema
    {
        return SiteForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return SitesTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSites::route('/'),
            'create' => CreateSite::route('/create'),
            'edit' => EditSite::route('/{record}/edit'),
        ];
    }
}
