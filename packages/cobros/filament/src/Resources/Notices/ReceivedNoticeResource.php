<?php

declare(strict_types=1);

namespace Walter\Cobros\Filament\Resources\Notices;

use BackedEnum;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use UnitEnum;
use Walter\Cobros\Filament\CobrosPlugin;
use Walter\Cobros\Filament\Resources\Notices\Pages\ListReceivedNotices;
use Walter\Cobros\Filament\Resources\Notices\Pages\ViewReceivedNotice;
use Walter\Cobros\Filament\Resources\Notices\Schemas\ReceivedNoticeInfolist;
use Walter\Cobros\Filament\Resources\Notices\Tables\ReceivedNoticesTable;
use Walter\Cobros\Filament\Support\Permissions;
use Walter\Cobros\Models\WebhookCall;

/**
 * Avisos de pago recibidos del banco (webhook o sondeo), en solo lectura.
 *
 * El payload ya viene **redactado** desde el núcleo: se muestran las claves
 * permitidas y nunca datos del pagador. La sede la aplica el scope del modelo,
 * de modo que cada usuario ve solo los avisos que le corresponden.
 */
class ReceivedNoticeResource extends Resource
{
    protected static ?string $model = WebhookCall::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxArrowDown;

    protected static ?int $navigationSort = 9;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return CobrosPlugin::make()->getNavigationGroup();
    }

    public static function getNavigationLabel(): string
    {
        return (string) __('cobros-filament::notices.nav');
    }

    public static function getModelLabel(): string
    {
        return (string) __('cobros-filament::notices.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return (string) __('cobros-filament::notices.plural');
    }

    public static function canAccess(): bool
    {
        return Permissions::viewNotices(Auth::user());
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

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return ReceivedNoticesTable::configure($table);
    }

    public static function infolist(Schema $schema): Schema
    {
        return ReceivedNoticeInfolist::configure($schema);
    }

    /**
     * @return array<string, PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListReceivedNotices::route('/'),
            'view' => ViewReceivedNotice::route('/{record}'),
        ];
    }
}
