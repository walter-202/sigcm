<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat\Filament\Resources\SiatInvoices;

use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use UnitEnum;
use Walter\Cobros\Siat\Filament\Resources\SiatInvoices\Pages\ListSiatInvoices;
use Walter\Cobros\Siat\Filament\Resources\SiatInvoices\Tables\SiatInvoicesTable;
use Walter\Cobros\Siat\Filament\SiatFilamentPlugin;
use Walter\Cobros\Siat\Models\SiatInvoice;

/** @extends \Filament\Resources\Resource<SiatInvoice> */
class SiatInvoiceResource extends Resource
{
    protected static ?string $model = SiatInvoice::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptPercent;

    protected static ?int $navigationSort = 30;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return self::plugin()?->getNavigationGroup();
    }

    public static function getNavigationLabel(): string
    {
        return (string) __('cobros-siat-filament::messages.invoices.nav');
    }

    public static function getModelLabel(): string
    {
        return (string) __('cobros-siat-filament::messages.invoices.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return (string) __('cobros-siat-filament::messages.invoices.plural');
    }

    /** @return Builder<SiatInvoice> */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $site = self::plugin()?->resolveCurrentSiteId();

        return $site === null ? $query : $query->where(SiatInvoice::cobrosTenantColumn(), $site);
    }

    public static function canAccess(): bool
    {
        $plugin = self::plugin();

        return $plugin instanceof SiatFilamentPlugin
            ? $plugin->canViewInvoices(Auth::user())
            : Auth::user() !== null;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return SiatInvoicesTable::configure($table);
    }

    /**
     * @return array<string, PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListSiatInvoices::route('/'),
        ];
    }

    private static function plugin(): ?SiatFilamentPlugin
    {
        $panel = Filament::getCurrentPanel();

        if ($panel === null || ! $panel->hasPlugin('filament-cobros-siat')) {
            return null;
        }

        $plugin = $panel->getPlugin('filament-cobros-siat');

        return $plugin instanceof SiatFilamentPlugin ? $plugin : null;
    }
}
