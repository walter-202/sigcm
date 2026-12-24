<?php

declare(strict_types=1);

return [
    'nav' => 'Inventory',
    'singular' => 'Inventory Item',
    'plural' => 'Inventory',
    'sections' => [
        'identity' => 'Identification & classification',
        'stock' => 'Stock, batch & expiry',
        'pricing' => 'Pricing & supplier',
    ],
    'fields' => [
        'item_type' => 'Type',
        'sku' => 'SKU / Code',
        'barcode' => 'Barcode',
        'name' => 'Name',
        'category' => 'Category',
        'unit' => 'Unit',
        'stock_quantity' => 'Current stock',
        'min_quantity' => 'Minimum stock',
        'batch_number' => 'Batch',
        'expires_at' => 'Expiration date',
        'unit_cost_cents' => 'Unit cost (cents)',
        'unit_price_cents' => 'Unit price (cents)',
        'supplier' => 'Supplier',
        'is_active' => 'Active',
        'quantity' => 'Quantity',
        'delta' => 'Adjustment (+/-)',
        'reason' => 'Reason',
    ],
    'filters' => [
        'low_stock' => 'Low stock only',
        'expired' => 'Expired only',
    ],
    'actions' => [
        'receive' => 'Receive stock',
        'dispense' => 'Dispense',
        'adjust' => 'Adjust',
        'waste' => 'Record waste',
    ],
    'messages' => [
        'received' => 'Stock received. New balance: :balance.',
        'dispensed' => 'Dispensed. New balance: :balance.',
        'adjusted' => 'Adjustment applied. New balance: :balance.',
        'wasted' => 'Waste recorded. New balance: :balance.',
        'error' => 'Could not record movement.',
    ],
    'kardex' => [
        'title' => 'Movement ledger (Kardex)',
        'type' => 'Movement',
        'delta' => 'Delta',
        'before' => 'Before',
        'after' => 'After',
        'batch' => 'Batch',
        'reason' => 'Reason',
        'created_at' => 'Date',
    ],
    'widget' => [
        'low_stock' => 'Low stock',
        'out_of_stock' => 'Out of stock',
        'expired' => 'Expired',
        'expiring_soon' => 'Expiring soon',
    ],
];
