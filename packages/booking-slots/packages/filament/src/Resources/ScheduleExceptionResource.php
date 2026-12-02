<?php

declare(strict_types=1);

namespace BookingSlots\Filament\Resources;

use BookingSlots\Filament\Models\ScheduleException;
use BookingSlots\Filament\Resources\Concerns\AuthorizesWithPolicy;
use BookingSlots\Filament\Resources\ScheduleExceptionResource\Pages\CreateScheduleException;
use BookingSlots\Filament\Resources\ScheduleExceptionResource\Pages\EditScheduleException;
use BookingSlots\Filament\Resources\ScheduleExceptionResource\Pages\ListScheduleExceptions;
use BookingSlots\Filament\Resources\ScheduleExceptionResource\Schemas\ScheduleExceptionForm;
use BookingSlots\Filament\Resources\ScheduleExceptionResource\Tables\ScheduleExceptionTable;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/**
 * CRUD de feriados, ausencias y atenciones extra
 * (opcional: `BookingSlotsPlugin::make()->holidays()`).
 */
class ScheduleExceptionResource extends Resource
{
    use AuthorizesWithPolicy;

    protected static ?string $model = ScheduleException::class;

    protected static ?string $slug = 'booking-slots/holidays';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedCake;

    protected static ?int $navigationSort = 11;

    public static function form(Schema $schema): Schema
    {
        return ScheduleExceptionForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ScheduleExceptionTable::configure($table);
    }

    public static function getModelLabel(): string
    {
        return __('booking-slots::booking.resources.exception.label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('booking-slots::booking.resources.exception.plural');
    }

    public static function getNavigationLabel(): string
    {
        return __('booking-slots::booking.resources.exception.navigation');
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('booking-slots::booking.resources.navigation_group');
    }

    public static function getRecordTitleAttribute(): ?string
    {
        return 'reason';
    }

    public static function getPages(): array
    {
        return [
            'index' => ListScheduleExceptions::route('/'),
            'create' => CreateScheduleException::route('/create'),
            'edit' => EditScheduleException::route('/{record}/edit'),
        ];
    }
}
