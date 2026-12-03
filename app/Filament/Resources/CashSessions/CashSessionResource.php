<?php

declare(strict_types=1);

namespace App\Filament\Resources\CashSessions;

use App\Enums\NavigationGroup;
use App\Filament\Resources\CashSessions\Pages\ListCashSessions;
use App\Filament\Resources\CashSessions\Pages\ViewCashSession;
use App\Filament\Resources\CashSessions\Tables\CashSessionsTable;
use App\Models\CashSession;
use BackedEnum;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Caja diaria por usuario y sede (#40, FIN-04).
 */
class CashSessionResource extends Resource
{
    protected static ?string $model = CashSession::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxStack;

    protected static ?int $navigationSort = 7;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return NavigationGroup::Agenda;
    }

    public static function getNavigationLabel(): string
    {
        return __('caja.nav');
    }

    public static function getModelLabel(): string
    {
        return __('caja.nav');
    }

    public static function getPluralModelLabel(): string
    {
        return __('caja.title');
    }

    public static function table(Table $table): Table
    {
        return CashSessionsTable::configure($table);
    }

    /**
     * La caja se abre y se cierra con acciones, no con un formulario libre.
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
            'index' => ListCashSessions::route('/'),
            'view' => ViewCashSession::route('/{record}'),
        ];
    }
}
