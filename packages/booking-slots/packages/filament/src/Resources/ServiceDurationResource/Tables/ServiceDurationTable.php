<?php

declare(strict_types=1);

namespace BookingSlots\Filament\Resources\ServiceDurationResource\Tables;

use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ServiceDurationTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('service_id')
            ->emptyStateHeading(__('booking-slots::booking.table.empty'))
            ->columns([
                TextColumn::make('service_type')
                    ->label(__('booking-slots::booking.fields.service_type')),
                TextColumn::make('service_id')
                    ->label(__('booking-slots::booking.fields.service'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('minutes')
                    ->label(__('booking-slots::booking.fields.minutes'))
                    ->badge()
                    ->sortable(),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
