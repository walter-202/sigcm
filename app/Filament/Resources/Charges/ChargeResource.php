<?php

declare(strict_types=1);

namespace App\Filament\Resources\Charges;

use App\Enums\NavigationGroup;
use App\Filament\Resources\Charges\Pages\ListCharges;
use App\Filament\Resources\Charges\Pages\ViewCharge;
use App\Filament\Resources\Charges\Schemas\ChargeInfolist;
use App\Filament\Resources\Charges\Tables\ChargesTable;
use App\Models\Charge;
use BackedEnum;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;
use Walter\Cobros\Enums\PaymentStatus;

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

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'public_id';

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return NavigationGroup::Billing;
    }

    public static function getNavigationLabel(): string
    {
        return __('caja.charges.nav');
    }

    /**
     * Contador en el menú: cobros con un pago pendiente de verificación que el
     * usuario puede aprobar. Es un atajo a la pestaña «Por verificar».
     */
    public static function getNavigationBadge(): ?string
    {
        $user = auth()->user();

        if ($user === null || ! $user->can('Verify:Payment')) {
            return null;
        }

        $count = static::pendingVerificationQuery()->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    /**
     * Cobros con al menos un pago en `pending_verification`, con el mismo
     * alcance de sede que el listado.
     */
    public static function pendingVerificationQuery(): Builder
    {
        return static::getEloquentQuery()
            ->whereHas('payments', fn (Builder $query): Builder => $query->where('status', PaymentStatus::PendingVerification->value));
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
