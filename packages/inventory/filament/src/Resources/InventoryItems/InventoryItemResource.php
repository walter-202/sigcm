<?php

declare(strict_types=1);

namespace Walter\Inventory\Filament\Resources\InventoryItems;

use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use UnitEnum;
use Walter\Inventory\Filament\InventoryFilamentPlugin;
use Walter\Inventory\Filament\Resources\InventoryItems\Pages\CreateInventoryItem;
use Walter\Inventory\Filament\Resources\InventoryItems\Pages\EditInventoryItem;
use Walter\Inventory\Filament\Resources\InventoryItems\Pages\ListInventoryItems;
use Walter\Inventory\Filament\Resources\InventoryItems\RelationManagers\MovementsRelationManager;
use Walter\Inventory\Filament\Resources\InventoryItems\Schemas\InventoryItemForm;
use Walter\Inventory\Filament\Resources\InventoryItems\Tables\InventoryItemsTable;
use Walter\Inventory\Models\InventoryItem;
use Walter\Inventory\Queries\InventoryAlertQuery;

/** @extends \Filament\Resources\Resource<InventoryItem> */
class InventoryItemResource extends Resource
{
    protected static ?string $model = InventoryItem::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCube;

    protected static ?int $navigationSort = 35;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return self::plugin()?->getNavigationGroup();
    }

    public static function getNavigationLabel(): string
    {
        return (string) __('inventory-filament::messages.nav');
    }

    public static function getModelLabel(): string
    {
        return (string) __('inventory-filament::messages.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return (string) __('inventory-filament::messages.plural');
    }

    public static function getNavigationBadge(): ?string
    {
        $summary = app(InventoryAlertQuery::class)->summary(self::currentSiteId());

        return $summary->totalAlerts() > 0 ? (string) $summary->totalAlerts() : null;
    }

    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'warning';
    }

    /** @return Builder<InventoryItem> */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $site = self::currentSiteId();

        return $site === null ? $query : $query->where(InventoryItem::tenantColumn(), $site);
    }

    public static function canAccess(): bool
    {
        $plugin = self::plugin();

        return $plugin instanceof InventoryFilamentPlugin
            ? $plugin->canAccess(Auth::user())
            : Auth::user() !== null;
    }

    public static function form(Schema $schema): Schema
    {
        return InventoryItemForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return InventoryItemsTable::configure($table);
    }

    /**
     * @return array<int, class-string>
     */
    public static function getRelations(): array
    {
        return [
            MovementsRelationManager::class,
        ];
    }

    /**
     * @return array<string, PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListInventoryItems::route('/'),
            'create' => CreateInventoryItem::route('/create'),
            'edit' => EditInventoryItem::route('/{record}/edit'),
        ];
    }

    public static function currentSiteId(): ?int
    {
        return self::plugin()?->resolveCurrentSiteId();
    }

    private static function plugin(): ?InventoryFilamentPlugin
    {
        $panel = Filament::getCurrentPanel();

        if ($panel === null || ! $panel->hasPlugin('filament-inventory')) {
            return null;
        }

        $plugin = $panel->getPlugin('filament-inventory');

        return $plugin instanceof InventoryFilamentPlugin ? $plugin : null;
    }
}
