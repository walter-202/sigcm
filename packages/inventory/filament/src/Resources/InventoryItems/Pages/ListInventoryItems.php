<?php

declare(strict_types=1);

namespace Walter\Inventory\Filament\Resources\InventoryItems\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Walter\Inventory\Filament\Resources\InventoryItems\InventoryItemResource;

class ListInventoryItems extends ListRecords
{
    protected static string $resource = InventoryItemResource::class;

    /**
     * @return array<int, CreateAction>
     */
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
