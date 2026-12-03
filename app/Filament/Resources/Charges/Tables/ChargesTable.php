<?php

declare(strict_types=1);

namespace App\Filament\Resources\Charges\Tables;

use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Walter\Cobros\Enums\ChargeState;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Money;

class ChargesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('public_id')
                    ->label(__('caja.charges.fields.code'))
                    ->copyable()
                    ->limit(14)
                    ->searchable(),
                TextColumn::make('concept')
                    ->label(__('caja.charges.fields.concept'))
                    ->searchable()
                    ->limit(40),
                TextColumn::make('appointment_id')
                    ->label(__('caja.charges.fields.appointment'))
                    ->formatStateUsing(fn ($state): string => $state ? "Cita #{$state}" : '—'),
                TextColumn::make('amount')
                    ->label(__('caja.charges.fields.amount'))
                    ->state(fn (Charge $record): string => $record->amount->format())
                    ->sortable(query: fn ($query, string $direction) => $query->orderBy('amount_cents', $direction)),
                TextColumn::make('paid_amount')
                    ->label(__('caja.charges.fields.paid'))
                    ->state(fn (Charge $record): string => Money::formatCents(
                        (int) $record->getAttribute('paid_amount_cents') ?: 0,
                    ))
                    ->badge()
                    ->color(fn (Charge $record): string => $record->isPaid() ? 'success' : 'gray'),
                TextColumn::make('status')
                    ->label(__('caja.charges.fields.status'))
                    ->badge()
                    ->formatStateUsing(fn (ChargeState $state): string => __('caja.charge_states.'.$state->value))
                    ->color(fn (ChargeState $state): string => match ($state) {
                        ChargeState::Paid => 'success',
                        ChargeState::Voided => 'danger',
                        ChargeState::RequiresReview => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('created_at')
                    ->label(__('caja.charges.fields.created_at'))
                    ->dateTime()
                    ->sortable(),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('status')
                    ->label(__('caja.charges.fields.status'))
                    ->options(fn (): array => collect(ChargeState::cases())
                        ->mapWithKeys(fn (ChargeState $state): array => [$state->value => __('caja.charge_states.'.$state->value)])
                        ->all()),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }
}
