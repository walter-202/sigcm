<?php

declare(strict_types=1);

namespace BookingSlots\Filament\Resources\ScheduleExceptionResource\Pages;

use BookingSlots\Filament\Resources\ScheduleExceptionResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListScheduleExceptions extends ListRecords
{
    protected static string $resource = ScheduleExceptionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
