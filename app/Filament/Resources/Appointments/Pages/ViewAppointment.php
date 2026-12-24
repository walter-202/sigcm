<?php

namespace App\Filament\Resources\Appointments\Pages;

use App\Filament\Resources\Appointments\AppointmentResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewAppointment extends ViewRecord
{
    protected static string $resource = AppointmentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            AppointmentResource::makeChargeAction(),
            AppointmentResource::makeAttendAction(),
            AppointmentResource::makeViewConsultationAction(),
            AppointmentResource::makeWaitlistAction(),
            AppointmentResource::makeRescheduleAction(),
            AppointmentResource::makeCancelAction(),
            EditAction::make(),
        ];
    }
}
