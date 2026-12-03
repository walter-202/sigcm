<?php

declare(strict_types=1);

namespace App\Filament\Resources\Charges;

use App\Enums\NavigationGroup;
use App\Filament\Resources\Charges\Pages\ListCharges;
use App\Filament\Resources\Charges\Pages\ViewCharge;
use App\Filament\Resources\Charges\Schemas\ChargeInfolist;
use App\Filament\Resources\Charges\Tables\ChargesTable;
use BackedEnum;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;
use Walter\Cobros\Models\Charge;

/**
 * Cobros de la clínica (#38–#39).
 *
 * Listado de solo lectura con las acciones de cobro y verificación; el cobro se
 * crea desde la cita, no a mano aquí.
 */
class ChargeResource extends Resource
{
    protected static ?string $model = Charge::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?int $navigationSort = 6;

    protected static ?string $recordTitleAttribute = 'public_id';

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return NavigationGroup::Agenda;
    }

    public static function getNavigationLabel(): string
    {
        return __('caja.charges.nav');
    }

    public static function getModelLabel(): string
    {
        return __('caja.charges.nav');
    }

    public static function getPluralModelLabel(): string
    {
        return __('caja.charges.title');
    }

    public static function infolist(Schema $schema): Schema
    {
        return ChargeInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ChargesTable::configure($table);
    }

    /**
     * El cobro se genera desde la cita; no se crea a mano.
     */
    public static function canCreate(): bool
    {
        return false;
    }

    /**
     * @return array<string, PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListCharges::route('/'),
            'view' => ViewCharge::route('/{record}'),
        ];
    }
}
