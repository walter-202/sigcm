<?php

declare(strict_types=1);

namespace BookingSlots\Filament\Resources;

use BookingSlots\Filament\Models\ServiceDuration;
use BookingSlots\Filament\Resources\Concerns\AuthorizesWithPolicy;
use BookingSlots\Filament\Resources\ServiceDurationResource\Pages\CreateServiceDuration;
use BookingSlots\Filament\Resources\ServiceDurationResource\Pages\EditServiceDuration;
use BookingSlots\Filament\Resources\ServiceDurationResource\Pages\ListServiceDurations;
use BookingSlots\Filament\Resources\ServiceDurationResource\Schemas\ServiceDurationForm;
use BookingSlots\Filament\Resources\ServiceDurationResource\Tables\ServiceDurationTable;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/**
 * CRUD de duraciones por servicio (opcional: `BookingSlotsPlugin::make()->serviceDurations()`).
 */
class ServiceDurationResource extends Resource
{
    use AuthorizesWithPolicy;

    protected static ?string $model = ServiceDuration::class;

    protected static ?string $slug = 'booking-slots/service-durations';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    protected static ?int $navigationSort = 12;

    public static function form(Schema $schema): Schema
    {
        return ServiceDurationForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ServiceDurationTable::configure($table);
    }

    public static function getModelLabel(): string
    {
        return __('booking-slots::booking.resources.service_duration.label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('booking-slots::booking.resources.service_duration.plural');
    }

    public static function getNavigationLabel(): string
    {
        return __('booking-slots::booking.resources.service_duration.navigation');
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('booking-slots::booking.resources.navigation_group');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListServiceDurations::route('/'),
            'create' => CreateServiceDuration::route('/create'),
            'edit' => EditServiceDuration::route('/{record}/edit'),
        ];
    }
}
