<?php

declare(strict_types=1);

namespace Walter\Inventory\Filament\Resources\InventoryItems\Pages;

use Filament\Resources\Pages\CreateRecord;
use Walter\Inventory\Filament\Resources\InventoryItems\InventoryItemResource;

class CreateInventoryItem extends CreateRecord
{
    protected static string $resource = InventoryItemResource::class;
}
