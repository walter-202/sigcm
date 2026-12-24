<?php

declare(strict_types=1);

namespace Walter\Inventory\Filament\Resources\InventoryItems\Pages;

use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Auth;
use Walter\Inventory\Filament\Resources\InventoryItems\InventoryItemResource;
use Walter\Inventory\Models\InventoryItem;
use Walter\Inventory\Services\InventoryService;

class CreateInventoryItem extends CreateRecord
{
    protected static string $resource = InventoryItemResource::class;

    /** @param array<string, mixed> $data */
    protected function handleRecordCreation(array $data): InventoryItem
    {
        $actorId = Auth::id();

        return app(InventoryService::class)->createItem(
            attributes: $data,
            tenantId: InventoryItemResource::currentSiteId(),
            initialQuantity: (int) ($data['stock_quantity'] ?? 0),
            performedBy: is_numeric($actorId) ? (int) $actorId : null,
        );
    }
}
