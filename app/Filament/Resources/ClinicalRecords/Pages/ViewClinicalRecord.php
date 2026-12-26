<?php

declare(strict_types=1);

namespace App\Filament\Resources\ClinicalRecords\Pages;

use App\Filament\Resources\ClinicalRecords\ClinicalRecordResource;
use App\Models\ClinicalRecord;
use App\Models\Patient;
use App\Models\User;
use App\Support\Audit\ClinicalAccess;
use App\Support\Audit\ClinicalCrossSiteAccess;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Auth;

class ViewClinicalRecord extends ViewRecord
{
    protected static string $resource = ClinicalRecordResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        $user = Auth::user();
        $clinicalRecord = $this->getRecord();

        if ($user instanceof User && $clinicalRecord instanceof ClinicalRecord && $clinicalRecord->patient instanceof Patient) {
            ClinicalAccess::record($user, $clinicalRecord->patient->id, 'clinical_records', (int) $clinicalRecord->getKey());
            ClinicalCrossSiteAccess::recordPatientReadIfCrossSite($user, $clinicalRecord->patient);
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
        ];
    }
}
