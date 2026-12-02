<?php

declare(strict_types=1);

namespace BookingSlots\Filament\Resources\ScheduleResource\Pages;

use BookingSlots\Filament\Resources\ScheduleResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditSchedule extends EditRecord
{
    protected static string $resource = ScheduleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
