<?php

namespace App\Filament\Resources\Patients\Pages;

use App\Filament\Resources\Patients\PatientResource;
use App\Support\Patients\PatientContactRules;
use Filament\Resources\Pages\CreateRecord;

class CreatePatient extends CreateRecord
{
    protected static string $resource = PatientResource::class;

    /**
     * Normaliza el celular antes de insertar: el formulario puede enviar
     * espacios o guiones y la base solo acepta el formato canónico.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return PatientContactRules::normalizeFormData($data);
    }
}
