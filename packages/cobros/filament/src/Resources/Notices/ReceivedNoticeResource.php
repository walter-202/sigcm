<?php

declare(strict_types=1);

namespace Walter\Cobros\Filament\Resources\Notices;

use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use UnitEnum;
use Walter\Cobros\Filament\CobrosPlugin;
use Walter\Cobros\Filament\Resources\Notices\Pages\ListReceivedNotices;
use Walter\Cobros\Filament\Resources\Notices\Pages\ViewReceivedNotice;
use Walter\Cobros\Filament\Resources\Notices\Schemas\ReceivedNoticeInfolist;
use Walter\Cobros\Filament\Resources\Notices\Tables\ReceivedNoticesTable;
use Walter\Cobros\Filament\Support\Permissions;
use Walter\Cobros\Filament\Support\SiteAccess;
use Walter\Cobros\Models\WebhookCall;

/**
 * Avisos de pago recibidos del banco (webhook o sondeo), en solo lectura.
 *
 * El payload se guarda redactado por el núcleo y, además, la vista solo pinta
 * una lista blanca de claves: nunca datos del pagador.
 *
 * Aislamiento por sede: `Walter\Cobros\Models\WebhookCall` no tiene scope
 * cuando la app no registra un `TenantResolver` (es el caso de sigcm), así que
 * el filtro se aplica aquí con la misma regla que `CobrosSiteScope`: cada
 * usuario ve las sedes que opera; `super_admin` ve todas; un aviso sin sede
 * (`site_id` nulo) solo lo ve quien está en modo «Todas».
 *
 * @extends resource<WebhookCall>
 */
class ReceivedNoticeResource extends Resource
{
    protected static ?string $model = WebhookCall::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxArrowDown;

    protected static ?int $navigationSort = 9;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        $panel = Filament::getCurrentPanel();

        if ($panel !== null && $panel->hasPlugin('filament-cobros')) {
            $plugin = $panel->getPlugin('filament-cobros');

            if ($plugin instanceof CobrosPlugin) {
                return $plugin->getNavigationGroup();
            }
        }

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

    /**
     * Solo los avisos de las sedes que el usuario opera.
     *
     * @return Builder<WebhookCall>
     */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();

        $user = Auth::user();

        if ($user === null) {
            return $query->whereRaw('1 = 0');
        }

        $column = (string) config('cobros.tenant.column', 'site_id');
        $siteIds = SiteAccess::siteIds($user);

        // `super_admin`: todas las sedes. Sus avisos sin sede («Todas») también.
        if ($siteIds === null) {
            return $query;
        }

        $query->whereIn($column, $siteIds === [] ? [-1] : $siteIds);

        // Un aviso sin sede solo es visible en modo «Todas»; quien tiene sedes
        // asignadas nunca lo ve.
        return $query;
    }

    /**
     * Un aviso de otra sede se comporta como inexistente (404 en la ficha).
     */
    public static function canView(Model $record): bool
    {
        if (! $record instanceof WebhookCall) {
            return false;
        }

        $user = Auth::user();

        if ($user === null || ! Permissions::viewNotice($user)) {
            return false;
        }

        $siteIds = SiteAccess::siteIds($user);

        if ($siteIds === null) {
            return true;
        }

        $siteId = $record->getAttribute((string) config('cobros.tenant.column', 'site_id'));

        return $siteId !== null && in_array((int) $siteId, $siteIds, true);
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
