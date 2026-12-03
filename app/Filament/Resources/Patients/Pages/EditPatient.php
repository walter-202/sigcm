<?php

namespace App\Filament\Resources\Patients\Pages;

use App\Filament\Resources\Patients\PatientResource;
use App\Support\Patients\PatientContactRules;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditPatient extends EditRecord
{
    protected static string $resource = PatientResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
        ];
    }

    /**
     * Normaliza el celular antes de guardar. Los pacientes históricos llegan
     * con formatos como `+591 71548210`; al editar cualquier otro campo se
     * guardan ya limpios, de modo que la regla de la base no los rechace.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        return PatientContactRules::normalizeFormData($data);
    }
}
