<?php

declare(strict_types=1);

return [
    'item_type' => [
        'medication' => 'Medicamento',
        'material' => 'Material / Insumo',
        'consumable' => 'Consumible',
    ],
    'movement_type' => [
        'stock_in' => 'Ingreso',
        'dispense_out' => 'Dispensación',
        'adjustment' => 'Ajuste',
        'return_in' => 'Devolución',
        'waste_out' => 'Merma / Baja',
    ],
    'errors' => [
        'quantity_must_be_positive' => 'La cantidad debe ser mayor a cero.',
        'inactive_item' => 'El ítem :item está inactivo y no admite dispensación.',
        'insufficient_stock' => 'Stock insuficiente para :item (disponible: :available, solicitado: :requested).',
        'expired_item' => 'El ítem :item está vencido (:date) y no puede dispensarse.',
        'negative_balance' => 'El ajuste dejaría el inventario de :item con saldo negativo.',
    ],
];
