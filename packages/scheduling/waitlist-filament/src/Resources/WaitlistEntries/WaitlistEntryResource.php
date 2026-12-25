<?php

declare(strict_types=1);

namespace Walter\Waitlist\Filament\Resources\WaitlistEntries;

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
use Walter\Waitlist\Enums\WaitlistStatus;
use Walter\Waitlist\Filament\Resources\WaitlistEntries\Pages\ListWaitlistEntries;
use Walter\Waitlist\Filament\Resources\WaitlistEntries\Tables\WaitlistEntriesTable;
use Walter\Waitlist\Filament\WaitlistFilamentPlugin;
use Walter\Waitlist\Models\WaitlistEntry;

/** @extends \Filament\Resources\Resource<WaitlistEntry> */
class WaitlistEntryResource extends Resource
{
    protected static ?string $model = WaitlistEntry::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQueueList;

    protected static ?int $navigationSort = 25;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return self::plugin()?->getNavigationGroup();
    }

    public static function getNavigationLabel(): string
    {
        return (string) __('waitlist-filament::messages.nav');
    }

    public static function getModelLabel(): string
    {
        return (string) __('waitlist-filament::messages.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return (string) __('waitlist-filament::messages.plural');
    }

    public static function getBreadcrumb(): string
    {
        return (string) __('waitlist-filament::messages.plural');
    }

    public static function getNavigationBadge(): ?string
    {
        $count = static::getEloquentQuery()
            ->whereIn('status', WaitlistStatus::activeValues())
            ->count();

        return $count > 0 ? (string) $count : null;
    }

    /** @return Builder<WaitlistEntry> */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $site = self::plugin()?->resolveCurrentSiteId();

        return $site === null ? $query : $query->where(WaitlistEntry::tenantColumn(), $site);
    }

    public static function canAccess(): bool
    {
        $plugin = self::plugin();

        return $plugin instanceof WaitlistFilamentPlugin
            ? $plugin->canAccess(Auth::user())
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
        $configured = WaitlistEntriesTable::configure($table);

        return self::plugin()?->configureTable($configured) ?? $configured;
    }

    /**
     * @return array<string, PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListWaitlistEntries::route('/'),
        ];
    }

    public static function plugin(): ?WaitlistFilamentPlugin
    {
        $panel = Filament::getCurrentPanel();

        if ($panel === null || ! $panel->hasPlugin('filament-waitlist')) {
            return null;
        }

        $plugin = $panel->getPlugin('filament-waitlist');

        return $plugin instanceof WaitlistFilamentPlugin ? $plugin : null;
    }
}
