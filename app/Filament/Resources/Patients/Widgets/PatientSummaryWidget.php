<?php

declare(strict_types=1);

namespace App\Filament\Resources\Patients\Widgets;

use App\Filament\Resources\ClinicalRecords\ClinicalRecordResource;
use App\Models\ClinicalRecord;
use App\Models\Patient;
use App\Models\PatientAllergy;
use App\Models\PatientCondition;
use App\Models\User;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\Widget;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\On;

class PatientSummaryWidget extends Widget implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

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
            $this->record = Patient::query()
                ->with(['clinicalRecord', 'allergies', 'conditions', 'privacyConsentBy'])
                ->find($patientId);
            $this->cachedSchemas = [];
        }
    }

    public function patientSummaryInfolist(Schema $schema): Schema
    {
        $patient = $this->loadedPatient();

        if ($patient === null) {
            return $schema->components([]);
        }

        $user = Auth::user();
        $canViewClinicalData = $user instanceof User && $user->can('viewAny', ClinicalRecord::class);
        $canViewAllergies = $user instanceof User && $user->can('viewAny', PatientAllergy::class);
        $activeAllergies = $patient->allergies->where('clinical_status', 'active')->values();
        $activeConditions = $canViewClinicalData
            ? $patient->conditions->where('clinical_status', 'active')->values()
            : collect();

        $allergySummaryText = $this->formatAllergies($activeAllergies);
        $hasClinicalPanel = $canViewAllergies || $canViewClinicalData;

        return $schema
            ->record($patient)
            ->components([
                Callout::make(__('sigcm.patients.cards.allergies_alert_heading'))
                    ->danger()
                    ->icon(Heroicon::OutlinedExclamationTriangle)
                    ->description(implode(' · ', $allergySummaryText))
                    ->visible(fn (): bool => $canViewAllergies && $activeAllergies->isNotEmpty()),

                Grid::make(['default' => 1, 'lg' => $hasClinicalPanel ? 3 : 2])
                    ->schema([
                        Section::make(__('sigcm.patients.cards.patient_data'))
                            ->icon(Heroicon::OutlinedIdentification)
                            ->compact()
                            ->columns(2)
                            ->schema([
                                TextEntry::make('document_display')
                                    ->label(__('sigcm.fields.document'))
                                    ->icon(Heroicon::OutlinedIdentification)
                                    ->copyable(fn (): bool => filled($patient->document_number))
                                    ->state(fn (): string => $patient->document_type && $patient->document_number
                                        ? "{$patient->document_type}-{$patient->document_number}"
                                        : (string) __('sigcm.patients.cards.no_document')),

                                TextEntry::make('status_badge')
                                    ->label(__('sigcm.fields.status'))
                                    ->badge()
                                    ->color(fn (): string => $patient->is_active ? 'success' : 'gray')
                                    ->state(fn (): string => $patient->is_active
                                        ? (string) __('sigcm.patients.cards.active')
                                        : (string) __('sigcm.patients.cards.inactive')),

                                TextEntry::make('birth_date_age')
                                    ->label(__('sigcm.fields.birth_date'))
                                    ->icon(Heroicon::OutlinedCake)
                                    ->state(function () use ($patient): string {
                                        if ($patient->birth_date === null) {
                                            return '-';
                                        }

                                        return $patient->birth_date->format('d/m/Y')
                                            .' ('
                                            .__('sigcm.patients.years_old', ['age' => $patient->birth_date->age])
                                            .')';
                                    }),

                                TextEntry::make('sex_display')
                                    ->label(__('sigcm.fields.sex'))
                                    ->badge()
                                    ->color('gray')
                                    ->state(fn (): string => $patient->sex_value?->getLabel() ?? '-'),

                                TextEntry::make('clinical_record_code')
                                    ->label(__('sigcm.fields.clinical_record'))
                                    ->badge()
                                    ->visible($canViewClinicalData)
                                    ->color(fn (): string => $patient->clinicalRecord !== null ? 'success' : 'gray')
                                    ->state(fn (): string => $patient->clinicalRecord !== null
                                        ? 'HC-'.str_pad((string) $patient->clinicalRecord->id, 4, '0', STR_PAD_LEFT)
                                        : (string) __('sigcm.patients.no_record'))
                                    ->url(fn (): ?string => $patient->clinicalRecord !== null
                                        ? ClinicalRecordResource::getUrl('view', ['record' => $patient->clinicalRecord])
                                        : null)
                                    ->columnSpanFull(),
                            ]),

                        Section::make(__('sigcm.patients.cards.contact_and_consent'))
                            ->icon(Heroicon::OutlinedPhone)
                            ->compact()
                            ->columns(1)
                            ->schema([
                                TextEntry::make('phone')
                                    ->label(__('sigcm.fields.phone'))
                                    ->icon(Heroicon::OutlinedPhone)
                                    ->copyable(fn (): bool => filled($patient->phone))
                                    ->placeholder('-'),

                                TextEntry::make('email')
                                    ->label(__('sigcm.fields.email'))
                                    ->icon(Heroicon::OutlinedEnvelope)
                                    ->copyable(fn (): bool => filled($patient->email))
                                    ->placeholder('-'),

                                TextEntry::make('address')
                                    ->label(__('sigcm.fields.address'))
                                    ->icon(Heroicon::OutlinedMapPin)
                                    ->placeholder('-'),

                                TextEntry::make('emergency_contact')
                                    ->label(__('sigcm.patients.cards.emergency_contact'))
                                    ->icon(Heroicon::OutlinedUserGroup)
                                    ->state(fn (): string => implode(' · ', array_filter([
                                        $patient->emergency_contact_name,
                                        $patient->emergency_contact_phone,
                                    ])) ?: '-'),

                                TextEntry::make('privacy_consent_summary')
                                    ->label(__('sigcm.fields.privacy_consent_at'))
                                    ->icon(Heroicon::OutlinedShieldCheck)
                                    ->color(fn (): string => $patient->hasPrivacyConsent() ? 'success' : 'warning')
                                    ->state(fn (): string => $patient->privacy_consent_summary),
                            ]),

                        Section::make(__('sigcm.patients.cards.clinical_alerts'))
                            ->icon(Heroicon::OutlinedHeart)
                            ->compact()
                            ->visible($hasClinicalPanel)
                            ->schema([
                                TextEntry::make('active_allergies_list')
                                    ->label(__('sigcm.patients.cards.active_allergies'))
                                    ->badge()
                                    ->visible($canViewAllergies)
                                    ->color(fn (): string => $activeAllergies->isNotEmpty() ? 'danger' : 'gray')
                                    ->state(fn (): array|string => $allergySummaryText !== []
                                        ? $allergySummaryText
                                        : (string) __('sigcm.patients.no_allergies')),

                                TextEntry::make('active_conditions_list')
                                    ->label(__('sigcm.patients.cards.chronic_conditions'))
                                    ->badge()
                                    ->visible($canViewClinicalData)
                                    ->color(fn (): string => $activeConditions->isNotEmpty() ? 'warning' : 'gray')
                                    ->state(function () use ($activeConditions): array|string {
                                        if ($activeConditions->isEmpty()) {
                                            return (string) __('sigcm.patients.no_conditions');
                                        }

                                        return $activeConditions
                                            ->take(4)
                                            ->map(static fn (PatientCondition $condition): string => ($condition->code ? "{$condition->code} · " : '').$condition->display)
                                            ->all();
                                    }),
                            ]),
                    ]),
            ]);
    }

    private function loadedPatient(): ?Patient
    {
        return $this->record?->loadMissing([
            'clinicalRecord',
            'allergies',
            'conditions',
            'privacyConsentBy',
        ]);
    }

    /**
     * @param  Collection<int, PatientAllergy>  $activeAllergies
     * @return list<string>
     */
    private function formatAllergies(Collection $activeAllergies): array
    {
        return $activeAllergies
            ->map(static function (PatientAllergy $allergy): string {
                $substance = (string) $allergy->getAttribute('substance');
                $severity = $allergy->getAttribute('severity');

                return filled($severity)
                    ? "{$substance} (".__("enums.allergy_severity.{$severity}").')'
                    : $substance;
            })
            ->values()
            ->all();
    }
}
