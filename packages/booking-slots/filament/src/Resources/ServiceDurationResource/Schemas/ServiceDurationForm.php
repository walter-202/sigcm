<?php

declare(strict_types=1);

namespace BookingSlots\Filament\Resources\ServiceDurationResource\Schemas;

use BookingSlots\Filament\Support\LookupField;
use BookingSlots\Filament\Support\ResourceOptions;
use BookingSlots\Filament\Support\TypeField;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;

class ServiceDurationForm
{
    public static function configure(Schema $schema): Schema
    {
        $serviceTypes = ResourceOptions::serviceTypes();

        return $schema
            ->components([
                TypeField::make('service_type', __('booking-slots::booking.fields.service_type'), $serviceTypes)
                    ->afterStateUpdated(static fn (Set $set): mixed => $set('service_id', null)),
                LookupField::make('service_id', __('booking-slots::booking.fields.service'), $serviceTypes, 'service_type'),
                TextInput::make('minutes')
                    ->label(__('booking-slots::booking.fields.minutes'))
                    ->integer()
                    ->minValue(5)
                    ->maxValue(24 * 60)
                    ->required(),
            ]);
    }
}
