<?php

declare(strict_types=1);

namespace Walter\Inventory\Filament\Resources\InventoryItems\Schemas;

use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Walter\Inventory\Enums\ItemType;

final class InventoryItemForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('inventory-filament::messages.sections.identity'))
                    ->columns(2)
                    ->schema([
                        Select::make('item_type')
                            ->label(__('inventory-filament::messages.fields.item_type'))
                            ->options(collect(ItemType::cases())
                                ->mapWithKeys(static fn (ItemType $type): array => [$type->value => $type->label()])
                                ->all())
                            ->default(ItemType::Medication->value)
                            ->required(),
                        TextInput::make('sku')
                            ->label(__('inventory-filament::messages.fields.sku'))
                            ->required()
                            ->maxLength(64),
                        TextInput::make('name')
                            ->label(__('inventory-filament::messages.fields.name'))
                            ->required()
                            ->maxLength(180),
                        TextInput::make('barcode')
                            ->label(__('inventory-filament::messages.fields.barcode'))
                            ->maxLength(64),
                        TextInput::make('category')
                            ->label(__('inventory-filament::messages.fields.category'))
                            ->maxLength(80),
                        TextInput::make('unit')
                            ->label(__('inventory-filament::messages.fields.unit'))
                            ->default('unidad')
                            ->required()
                            ->maxLength(32),
                    ]),
                Section::make(__('inventory-filament::messages.sections.stock'))
                    ->columns(2)
                    ->schema([
                        TextInput::make('stock_quantity')
                            ->label(__('inventory-filament::messages.fields.stock_quantity'))
                            ->integer()
                            ->minValue(0)
                            ->default(0)
                            ->disabledOn('edit')
                            ->required(),
                        TextInput::make('min_quantity')
                            ->label(__('inventory-filament::messages.fields.min_quantity'))
                            ->integer()
                            ->minValue(0)
                            ->default(0)
                            ->required(),
                        TextInput::make('batch_number')
                            ->label(__('inventory-filament::messages.fields.batch_number'))
                            ->maxLength(64),
                        DatePicker::make('expires_at')
                            ->label(__('inventory-filament::messages.fields.expires_at'))
                            ->displayFormat('d/m/Y'),
                    ]),
                Section::make(__('inventory-filament::messages.sections.pricing'))
                    ->columns(3)
                    ->schema([
                        TextInput::make('unit_cost_cents')
                            ->label(__('inventory-filament::messages.fields.unit_cost_cents'))
                            ->integer()
                            ->minValue(0)
                            ->default(0),
                        TextInput::make('unit_price_cents')
                            ->label(__('inventory-filament::messages.fields.unit_price_cents'))
                            ->integer()
                            ->minValue(0)
                            ->default(0),
                        TextInput::make('supplier')
                            ->label(__('inventory-filament::messages.fields.supplier'))
                            ->maxLength(120),
                        Toggle::make('is_active')
                            ->label(__('inventory-filament::messages.fields.is_active'))
                            ->default(true),
                    ]),
            ]);
    }
}
