<?php

namespace App\Filament\Resources\MedicalConsultations\Pages;

use App\Filament\Resources\MedicalConsultations\MedicalConsultationResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListMedicalConsultations extends ListRecords
{
    protected static string $resource = MedicalConsultationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
