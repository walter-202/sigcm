<?php

declare(strict_types=1);

return [
    'item_type' => [
        'medication' => 'Medication',
        'material' => 'Material / Supply',
        'consumable' => 'Consumable',
    ],
    'movement_type' => [
        'stock_in' => 'Stock In',
        'dispense_out' => 'Dispense',
        'adjustment' => 'Adjustment',
        'return_in' => 'Return',
        'waste_out' => 'Waste',
    ],
    'errors' => [
        'quantity_must_be_positive' => 'Quantity must be greater than zero.',
        'inactive_item' => 'Item :item is inactive and cannot be dispensed.',
        'insufficient_stock' => 'Insufficient stock for :item (available: :available, requested: :requested).',
        'expired_item' => 'Item :item expired on :date and cannot be dispensed.',
        'negative_balance' => 'The adjustment would leave :item with a negative stock balance.',
    ],
];
