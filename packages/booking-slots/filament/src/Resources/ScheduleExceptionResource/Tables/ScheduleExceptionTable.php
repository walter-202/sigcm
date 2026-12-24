<?php

declare(strict_types=1);

namespace BookingSlots\Filament\Resources\ScheduleExceptionResource\Tables;

use BookingSlots\Core\Enums\ExceptionKind;
use BookingSlots\Filament\Models\ScheduleException;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class ScheduleExceptionTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('starts_on', 'desc')
            ->emptyStateHeading(__('booking-slots::booking.table.empty'))
            ->columns([
                TextColumn::make('starts_on')
                    ->label(__('booking-slots::booking.fields.starts_on'))
                    ->date('d/m/Y')
                    ->sortable(),
                TextColumn::make('ends_on')
                    ->label(__('booking-slots::booking.fields.ends_on'))
                    ->date('d/m/Y')
                    ->placeholder('—')
                    ->sortable(),
                TextColumn::make('kind')
                    ->label(__('booking-slots::booking.fields.kind'))
                    ->badge()
                    ->formatStateUsing(static fn (ExceptionKind $state): string => __('booking-slots::booking.kinds.'.$state->value))
                    ->color(static fn (ExceptionKind $state): string => $state === ExceptionKind::Closed ? 'danger' : 'success'),
                TextColumn::make('scope_level')
                    ->label(__('booking-slots::booking.fields.scope_level'))
                    ->formatStateUsing(static fn (string $state): string => __('booking-slots::booking.scope_levels.'.$state))
                    ->badge()
                    ->color('gray'),
                TextColumn::make('scope_id')
                    ->label(__('booking-slots::booking.fields.scope'))
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('resource_id')
                    ->label(__('booking-slots::booking.fields.resource'))
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('starts_at')
                    ->label(__('booking-slots::booking.fields.starts_at'))
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('ends_at')
                    ->label(__('booking-slots::booking.fields.ends_at'))
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('reason')
                    ->label(__('booking-slots::booking.fields.reason'))
                    ->limit(40)
                    ->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('kind')
                    ->label(__('booking-slots::booking.fields.kind'))
                    ->options([
                        ExceptionKind::Closed->value => __('booking-slots::booking.kinds.closed'),
                        ExceptionKind::ExtraOpening->value => __('booking-slots::booking.kinds.extra_opening'),
                    ]),
                SelectFilter::make('scope_level')
                    ->label(__('booking-slots::booking.fields.scope_level'))
                    ->options([
                        ScheduleException::SCOPE_GLOBAL => __('booking-slots::booking.scope_levels.global'),
                        ScheduleException::SCOPE_SCOPE => __('booking-slots::booking.scope_levels.scope'),
                        ScheduleException::SCOPE_RESOURCE => __('booking-slots::booking.scope_levels.resource'),
                    ]),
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
