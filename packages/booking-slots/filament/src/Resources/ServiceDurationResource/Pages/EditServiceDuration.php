<?php

declare(strict_types=1);

namespace BookingSlots\Filament\Resources\ServiceDurationResource\Pages;

use BookingSlots\Filament\Resources\ServiceDurationResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditServiceDuration extends EditRecord
{
    protected static string $resource = ServiceDurationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
