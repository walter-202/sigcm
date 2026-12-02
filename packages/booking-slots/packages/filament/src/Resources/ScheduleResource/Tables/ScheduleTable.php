<?php

declare(strict_types=1);

namespace BookingSlots\Filament\Resources\ScheduleResource\Tables;

use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class ScheduleTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('day_of_week')
            ->emptyStateHeading(__('booking-slots::booking.table.empty'))
            ->columns([
                TextColumn::make('resource_id')
                    ->label(__('booking-slots::booking.fields.resource'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('resource_type')
                    ->label(__('booking-slots::booking.fields.resource_type'))
                    ->toggleable(),
                TextColumn::make('scope_id')
                    ->label(__('booking-slots::booking.fields.scope'))
                    ->placeholder(__('booking-slots::booking.fields.scope_any'))
                    ->sortable(),
                TextColumn::make('scope_type')
                    ->label(__('booking-slots::booking.fields.scope_type'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('day_of_week')
                    ->label(__('booking-slots::booking.fields.day_of_week'))
                    ->formatStateUsing(static fn (int $state): string => trans('booking-slots::booking.days')[$state] ?? (string) $state)
                    ->sortable(),
                TextColumn::make('start_time')
                    ->label(__('booking-slots::booking.fields.start_time'))
                    ->badge(),
                TextColumn::make('end_time')
                    ->label(__('booking-slots::booking.fields.end_time'))
                    ->badge(),
                TextColumn::make('slot_minutes')
                    ->label(__('booking-slots::booking.fields.slot_minutes'))
                    ->placeholder('—'),
                TextColumn::make('capacity')
                    ->label(__('booking-slots::booking.fields.capacity')),
                TextColumn::make('valid_from')
                    ->label(__('booking-slots::booking.fields.valid_from'))
                    ->date('d/m/Y')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('valid_until')
                    ->label(__('booking-slots::booking.fields.valid_until'))
                    ->date('d/m/Y')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('day_of_week')
                    ->label(__('booking-slots::booking.fields.day_of_week'))
                    ->options(trans('booking-slots::booking.days')),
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
