<?php

declare(strict_types=1);

namespace BookingSlots\Filament\Resources\ScheduleResource\Schemas;

use BookingSlots\Filament\Models\ResourceSchedule;
use BookingSlots\Filament\Support\LookupField;
use BookingSlots\Filament\Support\ResourceOptions;
use BookingSlots\Filament\Support\TypeField;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;

class ScheduleForm
{
    public static function configure(Schema $schema): Schema
    {
        $resourceTypes = ResourceOptions::resourceTypes();
        $scopeTypes = ResourceOptions::scopeTypes();

        return $schema
            ->components([
                Section::make(__('booking-slots::booking.sections.schedule'))
                    ->columns(2)
                    ->schema([
                        TypeField::make('resource_type', __('booking-slots::booking.fields.resource_type'), $resourceTypes)
                            ->afterStateUpdated(static fn (Set $set): mixed => $set('resource_id', null)),
                        LookupField::make('resource_id', __('booking-slots::booking.fields.resource'), $resourceTypes, 'resource_type'),
                        TypeField::make('scope_type', __('booking-slots::booking.fields.scope_type'), $scopeTypes)
                            ->required(false)
                            ->placeholder(__('booking-slots::booking.fields.scope_any')),
                        LookupField::make('scope_id', __('booking-slots::booking.fields.scope'), $scopeTypes, 'scope_type', required: false)
                            ->placeholder(__('booking-slots::booking.fields.scope_any')),
                        Select::make('day_of_week')
                            ->label(__('booking-slots::booking.fields.day_of_week'))
                            ->options(trans('booking-slots::booking.days'))
                            ->required()
                            ->native(false),
                        TimePicker::make('start_time')
                            ->label(__('booking-slots::booking.fields.start_time'))
                            ->seconds(false)
                            ->required(),
                        TimePicker::make('end_time')
                            ->label(__('booking-slots::booking.fields.end_time'))
                            ->seconds(false)
                            ->after('start_time')
                            ->required(),
                        TextInput::make('slot_minutes')
                            ->label(__('booking-slots::booking.fields.slot_minutes'))
                            ->integer()
                            ->minValue(ResourceSchedule::MIN_SLOT_MINUTES)
                            ->maxValue(24 * 60),
                        TextInput::make('capacity')
                            ->label(__('booking-slots::booking.fields.capacity'))
                            ->integer()
                            ->minValue(1)
                            ->default(1)
                            ->required(),
                    ]),
                Section::make(__('booking-slots::booking.sections.validity'))
                    ->columns(2)
                    ->collapsed()
                    ->schema([
                        DatePicker::make('valid_from')
                            ->label(__('booking-slots::booking.fields.valid_from')),
                        DatePicker::make('valid_until')
                            ->label(__('booking-slots::booking.fields.valid_until'))
                            ->afterOrEqual('valid_from'),
                    ]),
            ]);
    }
}
