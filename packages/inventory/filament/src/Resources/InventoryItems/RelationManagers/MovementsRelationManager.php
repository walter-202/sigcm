<?php

declare(strict_types=1);

namespace Walter\Inventory\Filament\Resources\InventoryItems\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Walter\Inventory\Enums\MovementType;

class MovementsRelationManager extends RelationManager
{
    protected static string $relationship = 'movements';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return (string) __('inventory-filament::messages.kardex.title');
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')
                    ->label(__('inventory-filament::messages.kardex.created_at'))
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),
                TextColumn::make('movement_type')
                    ->label(__('inventory-filament::messages.kardex.type'))
                    ->formatStateUsing(static fn (mixed $state): string => $state instanceof MovementType ? $state->label() : (string) $state)
                    ->badge(),
                TextColumn::make('quantity_delta')
                    ->label(__('inventory-filament::messages.kardex.delta')),
                TextColumn::make('balance_before')
                    ->label(__('inventory-filament::messages.kardex.before')),
                TextColumn::make('balance_after')
                    ->label(__('inventory-filament::messages.kardex.after')),
                TextColumn::make('batch_number')
                    ->label(__('inventory-filament::messages.kardex.batch'))
                    ->placeholder('—'),
                TextColumn::make('reason')
                    ->label(__('inventory-filament::messages.kardex.reason'))
                    ->placeholder('—'),
            ]);
    }
}
