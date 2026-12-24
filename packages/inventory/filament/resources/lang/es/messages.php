<?php

declare(strict_types=1);

return [
    'nav' => 'Inventario',
    'singular' => 'Ítem de inventario',
    'plural' => 'Inventario',
    'sections' => [
        'identity' => 'Identificación y clasificación',
        'stock' => 'Stock, lote y vencimiento',
        'pricing' => 'Costos y proveedor',
    ],
    'fields' => [
        'item_type' => 'Tipo',
        'sku' => 'SKU / Código',
        'barcode' => 'Código de barras',
        'name' => 'Nombre',
        'category' => 'Categoría',
        'unit' => 'Unidad',
        'stock_quantity' => 'Stock actual',
        'min_quantity' => 'Stock mínimo',
        'batch_number' => 'Lote',
        'expires_at' => 'Fecha de vencimiento',
        'unit_cost_cents' => 'Costo unitario (centavos)',
        'unit_price_cents' => 'Precio unitario (centavos)',
        'supplier' => 'Proveedor',
        'is_active' => 'Activo',
        'quantity' => 'Cantidad',
        'delta' => 'Ajuste (+/-)',
        'reason' => 'Motivo',
    ],
    'filters' => [
        'low_stock' => 'Solo stock bajo',
        'expired' => 'Solo vencidos',
    ],
    'actions' => [
        'receive' => 'Ingresar stock',
        'dispense' => 'Dispensar',
        'adjust' => 'Ajustar',
        'waste' => 'Registrar merma',
    ],
    'messages' => [
        'received' => 'Ingreso registrado. Nuevo saldo: :balance.',
        'dispensed' => 'Dispensación registrada. Nuevo saldo: :balance.',
        'adjusted' => 'Ajuste aplicado. Nuevo saldo: :balance.',
        'wasted' => 'Merma registrada. Nuevo saldo: :balance.',
        'error' => 'No se pudo registrar el movimiento.',
    ],
    'kardex' => [
        'title' => 'Kardex de movimientos',
        'type' => 'Movimiento',
        'delta' => 'Variación',
        'before' => 'Saldo anterior',
        'after' => 'Saldo posterior',
        'batch' => 'Lote',
        'reason' => 'Motivo',
        'created_at' => 'Fecha',
    ],
    'widget' => [
        'low_stock' => 'Stock bajo',
        'out_of_stock' => 'Agotados',
        'expired' => 'Vencidos',
        'expiring_soon' => 'Por vencer',
    ],
];
