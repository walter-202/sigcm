<?php

declare(strict_types=1);

namespace BookingSlots\Filament\Resources;

use BookingSlots\Filament\Models\ResourceSchedule;
use BookingSlots\Filament\Resources\Concerns\AuthorizesWithPolicy;
use BookingSlots\Filament\Resources\ScheduleResource\Pages\CreateSchedule;
use BookingSlots\Filament\Resources\ScheduleResource\Pages\EditSchedule;
use BookingSlots\Filament\Resources\ScheduleResource\Pages\ListSchedules;
use BookingSlots\Filament\Resources\ScheduleResource\Schemas\ScheduleForm;
use BookingSlots\Filament\Resources\ScheduleResource\Tables\ScheduleTable;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/**
 * CRUD de horarios semanales (opcional: `BookingSlotsPlugin::make()->schedules()`).
 */
class ScheduleResource extends Resource
{
    use AuthorizesWithPolicy;

    protected static ?string $model = ResourceSchedule::class;

    protected static ?string $slug = 'booking-slots/schedules';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static ?int $navigationSort = 10;

    public static function form(Schema $schema): Schema
    {
        return ScheduleForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ScheduleTable::configure($table);
    }

    public static function getModelLabel(): string
    {
        return __('booking-slots::booking.resources.schedule.label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('booking-slots::booking.resources.schedule.plural');
    }

    public static function getNavigationLabel(): string
    {
        return __('booking-slots::booking.resources.schedule.navigation');
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('booking-slots::booking.resources.navigation_group');
    }

    public static function getRecordTitleAttribute(): ?string
    {
        return null;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSchedules::route('/'),
            'create' => CreateSchedule::route('/create'),
            'edit' => EditSchedule::route('/{record}/edit'),
        ];
    }
}
