<?php

declare(strict_types=1);

namespace BookingSlots\Filament\Resources\ServiceDurationResource\Pages;

use BookingSlots\Filament\Resources\ServiceDurationResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListServiceDurations extends ListRecords
{
    protected static string $resource = ServiceDurationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
