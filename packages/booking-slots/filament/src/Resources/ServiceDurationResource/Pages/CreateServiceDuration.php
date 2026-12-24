<?php

declare(strict_types=1);

namespace BookingSlots\Filament\Resources\ServiceDurationResource\Pages;

use BookingSlots\Filament\Resources\ServiceDurationResource;
use Filament\Resources\Pages\CreateRecord;

class CreateServiceDuration extends CreateRecord
{
    protected static string $resource = ServiceDurationResource::class;
}
