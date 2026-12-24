<?php

declare(strict_types=1);

namespace BookingSlots\Filament\Resources\ScheduleResource\Pages;

use BookingSlots\Filament\Resources\ScheduleResource;
use Filament\Resources\Pages\CreateRecord;

class CreateSchedule extends CreateRecord
{
    protected static string $resource = ScheduleResource::class;
}
