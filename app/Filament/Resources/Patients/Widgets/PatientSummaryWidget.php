<?php

namespace App\Filament\Resources\Patients\Widgets;

use App\Filament\Resources\ClinicalRecords\ClinicalRecordResource;
use App\Models\Patient;
use Filament\Widgets\Widget;
use Livewire\Attributes\On;

class PatientSummaryWidget extends Widget
{
    protected static bool $isDiscovered = false;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.patients.widgets.patient-summary-widget';

    public ?Patient $record = null;

    /**
     * Recarga el paciente cuando la ficha registra el consentimiento.
     *
     * El widget es un componente Livewire anidado: refrescar el formulario de la
     * página no lo repinta, así que la página emite este evento tras guardar.
     */
    #[On('patient-record-updated')]
    public function refreshPatient(int|string|null $patientId = null): void
    {
        if ($patientId !== null && (int) $patientId === (int) $this->record?->getKey()) {
            $this->record = Patient::query()->find($patientId);
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $patient = $this->record?->loadMissing([
            'clinicalRecord',
            'allergies',
            'conditions',
        ]);

        if ($patient === null) {
            return [];
        }

        $canViewClinicalData = auth()->user()?->can('ViewAny:ClinicalRecord') ?? false;

        $activeAllergies = $patient->allergies
            ->where('clinical_status', 'active')
            ->values();

        $activeConditions = $patient->conditions
            ->where('clinical_status', 'active')
            ->values();

        $recordUrl = $patient->clinicalRecord !== null
            ? ClinicalRecordResource::getUrl('view', ['record' => $patient->clinicalRecord])
            : null;

        return [
            'patient' => $patient,
            'activeAllergies' => $activeAllergies,
            'activeConditions' => $canViewClinicalData ? $activeConditions : collect(),
            'recordUrl' => $canViewClinicalData ? $recordUrl : null,
            'canViewClinicalData' => $canViewClinicalData,
        ];
    }
}
