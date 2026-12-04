<?php

declare(strict_types=1);

namespace App\Filament\Resources\Services;

use App\Enums\NavigationGroup;
use App\Filament\Resources\Services\Pages\CreateService;
use App\Filament\Resources\Services\Pages\EditService;
use App\Filament\Resources\Services\Pages\ListServices;
use App\Filament\Resources\Services\RelationManagers\PricesRelationManager;
use App\Filament\Resources\Services\Schemas\ServiceForm;
use App\Filament\Resources\Services\Tables\ServicesTable;
use App\Models\Service;
use BackedEnum;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Catálogo de servicios (#37, FIN-01).
 *
 * **Decisión (P1-N ronda 1)**: el servicio es una entidad **global** del
 * catálogo. `super_admin` lo crea y edita; `admin_sede` lo consulta y solo
 * administra los **precios de su sede** (ver `PricesRelationManager`), no el
 * nombre, la duración ni el estado del servicio.
 */
class ServiceResource extends Resource
{
    protected static ?string $model = Service::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWrenchScrewdriver;

    protected static ?int $navigationSort = 5;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return NavigationGroup::ClinicalCare;
    }

    public static function getNavigationLabel(): string
    {
        return __('servicios.nav');
    }

    public static function getModelLabel(): string
    {
        return __('servicios.nav');
    }

    public static function getPluralModelLabel(): string
    {
        return __('servicios.title');
    }

    public static function form(Schema $schema): Schema
    {
        return ServiceForm::configure($schema);
    }

    /**
     * El nombre, la duración y el estado del servicio son del catálogo global:
     * un administrador de sede no los cambia.
     */
    public static function canCreate(): bool
    {
        return auth()->user()?->hasRole('super_admin') ?? false;
    }

    public static function canEdit(Model $record): bool
    {
        return auth()->user()?->hasRole('super_admin') ?? false;
    }

    public static function table(Table $table): Table
    {
        return ServicesTable::configure($table);
    }

    /**
     * @return array<class-string>
     */
    public static function getRelations(): array
    {
        return [
            PricesRelationManager::class,
        ];
    }

    /**
     * @return array<string, PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListServices::route('/'),
            'create' => CreateService::route('/create'),
            'edit' => EditService::route('/{record}/edit'),
        ];
    }
}
