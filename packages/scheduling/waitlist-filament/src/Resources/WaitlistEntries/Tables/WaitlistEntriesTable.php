<?php

declare(strict_types=1);

namespace Walter\Waitlist\Filament\Resources\WaitlistEntries\Tables;

use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Walter\Waitlist\Enums\WaitlistStatus;
use Walter\Waitlist\Exceptions\WaitlistException;
use Walter\Waitlist\Filament\Resources\WaitlistEntries\Pages\ListWaitlistEntries;
use Walter\Waitlist\Filament\Resources\WaitlistEntries\WaitlistEntryResource;
use Walter\Waitlist\Filament\WaitlistFilamentPlugin;
use Walter\Waitlist\Models\WaitlistEntry;
use Walter\Waitlist\Services\WaitlistService;

final class WaitlistEntriesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->stackedOnMobile()
            ->defaultSort(static fn (ListWaitlistEntries $livewire): string => $livewire->activeTab === WaitlistStatus::Offered->value
                ? 'offer_expires_at' : 'slot_starts_at')
            ->poll(static fn (ListWaitlistEntries $livewire): ?string => $livewire->activeTab === WaitlistStatus::Offered->value ? '30s' : null)
            ->columns([
                TextColumn::make('resource_key')
                    ->label(__('waitlist-filament::messages.columns.resource_key'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('subscriber_id')
                    ->label(__('waitlist-filament::messages.columns.subscriber'))
                    ->formatStateUsing(static function (WaitlistEntry $record): string {
                        $plugin = WaitlistEntryResource::plugin();

                        return $plugin instanceof WaitlistFilamentPlugin
                            ? $plugin->formatSubscriber($record)
                            : "{$record->subscriber_type}#{$record->subscriber_id}";
                    }),
                TextColumn::make('slot_starts_at')
                    ->label(__('waitlist-filament::messages.columns.slot_starts_at'))
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),
                TextColumn::make('slot_ends_at')
                    ->label(__('waitlist-filament::messages.columns.slot_ends_at'))
                    ->dateTime('H:i'),
                TextColumn::make('priority')
                    ->label(__('waitlist-filament::messages.columns.priority'))
                    ->sortable(),
                TextColumn::make('status')
                    ->label(__('waitlist-filament::messages.columns.status'))
                    ->formatStateUsing(static fn (mixed $state): string => $state instanceof WaitlistStatus ? $state->label() : (string) $state)
                    ->color(static fn (mixed $state): string => match ($state) {
                        WaitlistStatus::Waiting => 'info',
                        WaitlistStatus::Offered => 'warning',
                        WaitlistStatus::Booked => 'success',
                        WaitlistStatus::Expired, WaitlistStatus::Cancelled => 'gray',
                        default => 'gray',
                    })
                    ->badge(),
                TextColumn::make('offer_expires_at')
                    ->label(__('waitlist-filament::messages.columns.offer_expires_at'))
                    ->dateTime('d/m/Y H:i')
                    ->description(static function (WaitlistEntry $record): ?string {
                        if ($record->status !== WaitlistStatus::Offered || $record->offer_expires_at === null) {
                            return null;
                        }

                        $minutes = (int) ceil(now()->diffInMinutes($record->offer_expires_at, false));

                        return $minutes <= 0
                            ? __('waitlist-filament::messages.messages.elapsed')
                            : trans_choice('waitlist-filament::messages.messages.remaining', $minutes);
                    })
                    ->placeholder('—'),
            ])
            ->recordActions(array_filter([
                WaitlistEntryResource::plugin()?->makeBookingAction(),
                Action::make('reconcile')
                    ->label(__('waitlist-filament::messages.actions.reconcile'))
                    ->icon(Heroicon::OutlinedBellAlert)
                    ->color('warning')
                    ->visible(static fn (WaitlistEntry $record): bool => $record->status === WaitlistStatus::Waiting)
                    ->action(static function (WaitlistEntry $record): void {
                        $offered = app(WaitlistService::class)->reconcileSlot(
                            tenantId: $record->tenantId(),
                            resourceKey: (string) $record->resource_key,
                            startsAt: $record->slot_starts_at->toImmutable(),
                            endsAt: $record->slot_ends_at->toImmutable(),
                        );

                        Notification::make()
                            ->title($offered instanceof WaitlistEntry
                                ? __('waitlist-filament::messages.messages.offered')
                                : __('waitlist-filament::messages.messages.no_offer'))
                            ->{$offered instanceof WaitlistEntry ? 'success' : 'info'}()
                            ->send();
                    }),
                Action::make('leave')
                    ->label(__('waitlist-filament::messages.actions.leave'))
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(static fn (WaitlistEntry $record): bool => $record->canLeave())
                    ->action(static function (WaitlistEntry $record): void {
                        try {
                            app(WaitlistService::class)->leave($record);

                            Notification::make()
                                ->title(__('waitlist-filament::messages.messages.cancelled'))
                                ->success()
                                ->send();
                        } catch (WaitlistException $exception) {
                            Notification::make()
                                ->title(__('waitlist-filament::messages.messages.error'))
                                ->body($exception->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),
            ]));
    }
}
