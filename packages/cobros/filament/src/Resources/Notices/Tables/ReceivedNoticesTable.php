<?php

declare(strict_types=1);

namespace Walter\Cobros\Filament\Resources\Notices\Tables;

use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Walter\Cobros\Enums\WebhookVerdict;
use Walter\Cobros\Filament\Support\SiteContext;

class ReceivedNoticesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')
                    ->label(__('cobros-filament::notices.fields.id'))
                    ->formatStateUsing(fn (int $state): string => "#{$state}")
                    ->sortable(),
                TextColumn::make('driver')
                    ->label(__('cobros-filament::notices.fields.driver'))
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn (string $state): string => (string) __('cobros-filament::notices.drivers.'.$state))
                    ->searchable(),
                TextColumn::make('site_id')
                    ->label(__('cobros-filament::notices.fields.site'))
                    ->formatStateUsing(fn (?int $state): string => app(SiteContext::class)->name($state)),
                TextColumn::make('verdict')
                    ->label(__('cobros-filament::notices.fields.verdict'))
                    ->badge()
                    ->formatStateUsing(fn (WebhookVerdict $state): string => (string) __('cobros-filament::notices.verdicts.'.$state->value))
                    ->color(fn (WebhookVerdict $state): string => match ($state) {
                        WebhookVerdict::Signed => 'success',
                        WebhookVerdict::UnsignedNeedsPoll => 'warning',
                        WebhookVerdict::Invalid => 'danger',
                    }),
                TextColumn::make('external_id')
                    ->label(__('cobros-filament::notices.fields.external_id'))
                    ->limit(24)
                    ->searchable(),
                TextColumn::make('payment_id')
                    ->label(__('cobros-filament::notices.fields.payment'))
                    ->formatStateUsing(fn (?int $state): string => $state ? "#{$state}" : '—'),
                TextColumn::make('process_attempts')
                    ->label(__('cobros-filament::notices.fields.attempts'))
                    ->numeric()
                    ->alignCenter(),
                TextColumn::make('processed_at')
                    ->label(__('cobros-filament::notices.fields.processed_at'))
                    ->dateTime()
                    ->placeholder(__('cobros-filament::notices.pending'))
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label(__('cobros-filament::notices.fields.received_at'))
                    ->dateTime()
                    ->sortable(),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('verdict')
                    ->label(__('cobros-filament::notices.fields.verdict'))
                    ->options(fn (): array => collect(WebhookVerdict::cases())
                        ->mapWithKeys(fn (WebhookVerdict $verdict): array => [
                            $verdict->value => (string) __('cobros-filament::notices.verdicts.'.$verdict->value),
                        ])
                        ->all()),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }
}
