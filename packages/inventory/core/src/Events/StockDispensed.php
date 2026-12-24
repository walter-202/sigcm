<?php

declare(strict_types=1);

namespace Walter\Inventory\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Walter\Inventory\Models\InventoryItem;
use Walter\Inventory\Models\InventoryMovement;

final class StockDispensed
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly InventoryItem $item,
        public readonly InventoryMovement $movement,
    ) {}
}
