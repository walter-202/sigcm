<?php

declare(strict_types=1);

namespace BookingSlots\Filament\Resources\ScheduleExceptionResource\Pages;

use BookingSlots\Filament\Resources\ScheduleExceptionResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditScheduleException extends EditRecord
{
    protected static string $resource = ScheduleExceptionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
