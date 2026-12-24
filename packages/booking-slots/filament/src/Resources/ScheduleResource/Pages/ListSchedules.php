<?php

declare(strict_types=1);

namespace BookingSlots\Filament\Resources\ScheduleResource\Pages;

use BookingSlots\Filament\Resources\ScheduleResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListSchedules extends ListRecords
{
    protected static string $resource = ScheduleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
