<?php

declare(strict_types=1);

namespace Walter\Inventory\Filament\Resources\InventoryItems\Tables;

use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Walter\Inventory\Enums\ItemType;
use Walter\Inventory\Exceptions\InventoryException;
use Walter\Inventory\Models\InventoryItem;
use Walter\Inventory\Services\InventoryService;

final class InventoryItemsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('name', 'asc')
            ->columns([
                TextColumn::make('sku')
                    ->label(__('inventory-filament::messages.fields.sku'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('name')
                    ->label(__('inventory-filament::messages.fields.name'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('item_type')
                    ->label(__('inventory-filament::messages.fields.item_type'))
                    ->formatStateUsing(static fn (mixed $state): string => $state instanceof ItemType ? $state->label() : (string) $state)
                    ->badge(),
                TextColumn::make('stock_quantity')
                    ->label(__('inventory-filament::messages.fields.stock_quantity'))
                    ->color(static fn (InventoryItem $record): string => $record->isLowStock() ? 'danger' : 'success')
                    ->sortable(),
                TextColumn::make('min_quantity')
                    ->label(__('inventory-filament::messages.fields.min_quantity')),
                TextColumn::make('batch_number')
                    ->label(__('inventory-filament::messages.fields.batch_number'))
                    ->placeholder('—'),
                TextColumn::make('expires_at')
                    ->label(__('inventory-filament::messages.fields.expires_at'))
                    ->date('d/m/Y')
                    ->color(static fn (InventoryItem $record): string => $record->isExpired() ? 'danger' : 'gray')
                    ->placeholder('—')
                    ->sortable(),
                IconColumn::make('is_active')
                    ->label(__('inventory-filament::messages.fields.is_active'))
                    ->boolean(),
            ])
            ->filters([
                SelectFilter::make('item_type')
                    ->label(__('inventory-filament::messages.fields.item_type'))
                    ->options(collect(ItemType::cases())
                        ->mapWithKeys(static fn (ItemType $type): array => [$type->value => $type->label()])
                        ->all()),
                Filter::make('low_stock')
                    ->label(__('inventory-filament::messages.filters.low_stock'))
                    ->query(static fn (Builder $query): Builder => $query->whereColumn('stock_quantity', '<=', 'min_quantity')),
                Filter::make('expired')
                    ->label(__('inventory-filament::messages.filters.expired'))
                    ->query(static fn (Builder $query): Builder => $query
                        ->whereNotNull('expires_at')
                        ->whereDate('expires_at', '<', Carbon::today()->toDateString())),
            ])
            ->recordActions([
                Action::make('receive')
                    ->label(__('inventory-filament::messages.actions.receive'))
                    ->icon(Heroicon::OutlinedPlusCircle)
                    ->color('success')
                    ->schema([
                        TextInput::make('quantity')
                            ->label(__('inventory-filament::messages.fields.quantity'))
                            ->integer()
                            ->minValue(1)
                            ->required(),
                        TextInput::make('batch_number')
                            ->label(__('inventory-filament::messages.fields.batch_number'))
                            ->maxLength(64),
                        TextInput::make('reason')
                            ->label(__('inventory-filament::messages.fields.reason'))
                            ->maxLength(300),
                    ])
                    ->action(static function (InventoryItem $record, array $data): void {
                        try {
                            $actorId = Auth::id();
                            $movement = app(InventoryService::class)->receiveStock(
                                item: $record,
                                quantity: (int) $data['quantity'],
                                performedBy: is_numeric($actorId) ? (int) $actorId : null,
                                batchNumber: filled($data['batch_number'] ?? null) ? (string) $data['batch_number'] : null,
                                reason: filled($data['reason'] ?? null) ? (string) $data['reason'] : null,
                            );

                            Notification::make()
                                ->title(__('inventory-filament::messages.messages.received', ['balance' => $movement->balance_after]))
                                ->success()
                                ->send();
                        } catch (InventoryException $exception) {
                            Notification::make()
                                ->title(__('inventory-filament::messages.messages.error'))
                                ->body($exception->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),
                Action::make('dispense')
                    ->label(__('inventory-filament::messages.actions.dispense'))
                    ->icon(Heroicon::OutlinedMinusCircle)
                    ->color('warning')
                    ->schema([
                        TextInput::make('quantity')
                            ->label(__('inventory-filament::messages.fields.quantity'))
                            ->integer()
                            ->minValue(1)
                            ->required(),
                        TextInput::make('reason')
                            ->label(__('inventory-filament::messages.fields.reason'))
                            ->maxLength(300),
                    ])
                    ->action(static function (InventoryItem $record, array $data): void {
                        try {
                            $actorId = Auth::id();
                            $movement = app(InventoryService::class)->dispense(
                                item: $record,
                                quantity: (int) $data['quantity'],
                                performedBy: is_numeric($actorId) ? (int) $actorId : null,
                                reason: filled($data['reason'] ?? null) ? (string) $data['reason'] : null,
                            );

                            Notification::make()
                                ->title(__('inventory-filament::messages.messages.dispensed', ['balance' => $movement->balance_after]))
                                ->success()
                                ->send();
                        } catch (InventoryException $exception) {
                            Notification::make()
                                ->title(__('inventory-filament::messages.messages.error'))
                                ->body($exception->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),
                Action::make('waste')
                    ->label(__('inventory-filament::messages.actions.waste'))
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->schema([
                        TextInput::make('quantity')
                            ->label(__('inventory-filament::messages.fields.quantity'))
                            ->integer()
                            ->minValue(1)
                            ->required(),
                        TextInput::make('reason')
                            ->label(__('inventory-filament::messages.fields.reason'))
                            ->required()
                            ->maxLength(300),
                    ])
                    ->action(static function (InventoryItem $record, array $data): void {
                        try {
                            $actorId = Auth::id();
                            $movement = app(InventoryService::class)->recordWaste(
                                item: $record,
                                quantity: (int) $data['quantity'],
                                reason: (string) $data['reason'],
                                performedBy: is_numeric($actorId) ? (int) $actorId : null,
                            );

                            Notification::make()
                                ->title(__('inventory-filament::messages.messages.wasted', ['balance' => $movement->balance_after]))
                                ->success()
                                ->send();
                        } catch (InventoryException $exception) {
                            Notification::make()
                                ->title(__('inventory-filament::messages.messages.error'))
                                ->body($exception->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),
            ]);
    }
}
