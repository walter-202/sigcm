<?php

declare(strict_types=1);

namespace Walter\Inventory\Filament\Resources\InventoryItems\Pages;

use Filament\Resources\Pages\EditRecord;
use Walter\Inventory\Filament\Resources\InventoryItems\InventoryItemResource;

class EditInventoryItem extends EditRecord
{
    protected static string $resource = InventoryItemResource::class;
}
