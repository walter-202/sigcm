<?php

declare(strict_types=1);

namespace BookingSlots\Filament\Resources\ScheduleExceptionResource\Schemas;

use BookingSlots\Core\Enums\ExceptionKind;
use BookingSlots\Filament\Models\ScheduleException;
use BookingSlots\Filament\Support\LookupField;
use BookingSlots\Filament\Support\ResourceOptions;
use BookingSlots\Filament\Support\TypeField;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TimePicker;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;

class ScheduleExceptionForm
{
    public static function configure(Schema $schema): Schema
    {
        $resourceTypes = ResourceOptions::resourceTypes();
        $scopeTypes = ResourceOptions::scopeTypes();

        return $schema
            ->components([
                Section::make(__('booking-slots::booking.sections.exception'))
                    ->columns(2)
                    ->schema([
                        Select::make('kind')
                            ->label(__('booking-slots::booking.fields.kind'))
                            ->options([
                                ExceptionKind::Closed->value => __('booking-slots::booking.kinds.closed'),
                                ExceptionKind::ExtraOpening->value => __('booking-slots::booking.kinds.extra_opening'),
                            ])
                            ->default(ExceptionKind::Closed->value)
                            ->required()
                            ->native(false),
                        Select::make('scope_level')
                            ->label(__('booking-slots::booking.fields.scope_level'))
                            ->options([
                                ScheduleException::SCOPE_GLOBAL => __('booking-slots::booking.scope_levels.global'),
                                ScheduleException::SCOPE_SCOPE => __('booking-slots::booking.scope_levels.scope'),
                                ScheduleException::SCOPE_RESOURCE => __('booking-slots::booking.scope_levels.resource'),
                            ])
                            ->default(ScheduleException::SCOPE_GLOBAL)
                            ->required()
                            ->live()
                            ->native(false),
                        TypeField::make('resource_type', __('booking-slots::booking.fields.resource_type'), $resourceTypes)
                            ->visible(static fn (Get $get): bool => $get('scope_level') === ScheduleException::SCOPE_RESOURCE)
                            ->required(static fn (Get $get): bool => $get('scope_level') === ScheduleException::SCOPE_RESOURCE)
                            ->afterStateUpdated(static fn (Set $set): mixed => $set('resource_id', null)),
                        LookupField::make('resource_id', __('booking-slots::booking.fields.resource'), $resourceTypes, 'resource_type', required: false)
                            ->visible(static fn (Get $get): bool => $get('scope_level') === ScheduleException::SCOPE_RESOURCE)
                            ->required(static fn (Get $get): bool => $get('scope_level') === ScheduleException::SCOPE_RESOURCE),
                        TypeField::make('scope_type', __('booking-slots::booking.fields.scope_type'), $scopeTypes)
                            ->visible(static fn (Get $get): bool => $get('scope_level') !== ScheduleException::SCOPE_GLOBAL)
                            ->required(false)
                            ->placeholder(__('booking-slots::booking.fields.scope_any')),
                        LookupField::make('scope_id', __('booking-slots::booking.fields.scope'), $scopeTypes, 'scope_type', required: false)
                            ->visible(static fn (Get $get): bool => $get('scope_level') !== ScheduleException::SCOPE_GLOBAL)
                            ->required(static fn (Get $get): bool => $get('scope_level') === ScheduleException::SCOPE_SCOPE),
                    ]),
                Section::make(__('booking-slots::booking.sections.validity'))
                    ->columns(2)
                    ->schema([
                        DatePicker::make('starts_on')
                            ->label(__('booking-slots::booking.fields.starts_on'))
                            ->required(),
                        DatePicker::make('ends_on')
                            ->label(__('booking-slots::booking.fields.ends_on'))
                            ->afterOrEqual('starts_on'),
                        TimePicker::make('starts_at')
                            ->label(__('booking-slots::booking.fields.starts_at'))
                            ->seconds(false)
                            ->required(static fn (Get $get): bool => $get('kind') === ExceptionKind::ExtraOpening->value),
                        TimePicker::make('ends_at')
                            ->label(__('booking-slots::booking.fields.ends_at'))
                            ->seconds(false)
                            ->after('starts_at')
                            ->required(static fn (Get $get): bool => $get('kind') === ExceptionKind::ExtraOpening->value),
                        Textarea::make('reason')
                            ->label(__('booking-slots::booking.fields.reason'))
                            ->rows(2)
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}
