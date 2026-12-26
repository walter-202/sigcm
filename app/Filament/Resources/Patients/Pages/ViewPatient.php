<?php

namespace App\Filament\Resources\Patients\Pages;

use App\Filament\Resources\Appointments\AppointmentResource;
use App\Filament\Resources\MedicalConsultations\MedicalConsultationResource;
use App\Filament\Resources\Patients\PatientResource;
use App\Filament\Resources\Patients\Widgets\PatientSummaryWidget;
use App\Models\Appointment;
use App\Models\AuditEvent;
use App\Models\MedicalConsultation;
use App\Models\Patient;
use App\Models\User;
use App\Queries\AuditoriaContextualQuery;
use App\Support\Audit\ClinicalAccess;
use App\Support\Audit\ClinicalCrossSiteAccess;
use App\Support\Audit\EmergencyAccessAction;
use App\Support\Clinical\ConsentActions;
use App\Support\Cobros\ChargeShortcutAction;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;

class ViewPatient extends ViewRecord
{
    protected static string $resource = PatientResource::class;

    /**
     * La historia clínica es compartida entre sedes: abrir el expediente de un
     * paciente de otra sede deja rastro `READ` (con ventana de deduplicación, así
     * que recargar no infla la bitácora).
     */
    public function mount(int|string $record): void
    {
        parent::mount($record);

        $user = Auth::user();
        $patient = $this->getRecord();

        if ($user instanceof User && $patient instanceof Patient) {
            ClinicalAccess::record($user, $patient->id, 'patients', $patient->id);
            ClinicalCrossSiteAccess::recordPatientReadIfCrossSite($user, $patient);
        }
    }

    public function hasCombinedRelationManagerTabsWithContent(): bool
    {
        return true;
    }

    public function getContentTabLabel(): ?string
    {
        return __('sigcm.patients.summary_tab');
    }

    public function getContentTabIcon(): string|BackedEnum|Htmlable|null
    {
        return Heroicon::OutlinedClipboardDocumentList;
    }

    /**
     * Cabecera con edad y sexo del paciente, junto a su identificación.
     */
    public function getSubheading(): string|Htmlable|null
    {
        /** @var Patient $patient */
        $patient = $this->getRecord();

        $parts = array_filter([
            $patient->document_type && $patient->document_number
                ? "{$patient->document_type} {$patient->document_number}"
                : null,
            $patient->age !== null
                ? __('sigcm.patients.years_old', ['age' => $patient->age])
                : null,
            $patient->sex_value?->getLabel(),
        ]);

        return $parts === [] ? null : implode(' · ', $parts);
    }

    protected function getHeaderWidgets(): array
    {
        return [
            PatientSummaryWidget::class,
        ];
    }

    protected function getHeaderActions(): array
    {
        /** @var Patient $subject */
        $subject = $this->getRecord();

        return [
            ConsentActions::make($subject),
            EmergencyAccessAction::make(),
            Action::make('nuevaConsulta')
                ->label(__('sigcm.actions.new_consultation'))
                ->icon(Heroicon::OutlinedClipboardDocumentCheck)
                ->color('primary')
                ->visible(fn (): bool => Auth::user()?->can('create', MedicalConsultation::class) ?? false)
                ->url(fn (): string => MedicalConsultationResource::getUrl('create', [
                    'patient_id' => $this->getRecord()->getKey(),
                ])),
            Action::make('nuevaCita')
                ->label(__('sigcm.actions.new_appointment'))
                ->icon(Heroicon::OutlinedCalendarDays)
                ->color(fn (): string => (Auth::user()?->can('create', MedicalConsultation::class) ?? false) ? 'info' : 'primary')
                ->visible(fn (): bool => Auth::user()?->can('create', Appointment::class) ?? false)
                ->url(fn (): string => AppointmentResource::getUrl('create', [
                    'patient_id' => $this->getRecord()->getKey(),
                ])),
            ChargeShortcutAction::forPatient(),
            EditAction::make()
                ->color('gray'),
            Action::make('registrarConsentimiento')
                ->label(__('sigcm.patients.consent.action'))
                ->icon(Heroicon::OutlinedShieldCheck)
                ->color('warning')
                ->requiresConfirmation()
                ->modalHeading(__('sigcm.patients.consent.modal_heading'))
                ->modalDescription(__('sigcm.patients.consent.modal_description'))
                ->visible(function (): bool {
                    /** @var Patient $patient */
                    $patient = $this->getRecord();

                    return $patient->hasPrivacyConsent() === false
                        && (Auth::user()?->can('update', $patient) ?? false);
                })
                ->action(function (): void {
                    /** @var Patient $patient */
                    $patient = $this->getRecord();

                    $patient->forceFill([
                        'privacy_consent_at' => now(),
                        'privacy_consent_by_user_id' => Auth::id(),
                    ])->save();

                    Notification::make()
                        ->title(__('sigcm.patients.consent.registered_title'))
                        ->body(__('sigcm.patients.consent.registered_body'))
                        ->success()
                        ->send();

                    // Recarga el registro y vuelve a llenar el formulario para que
                    // el campo deshabilitado muestre la fecha y el usuario en esta
                    // misma respuesta (no solo tras recargar la página).
                    $this->record = $patient->refresh();

                    /** @var Patient $patient */
                    $patient = $this->record;
                    $patient->unsetRelation('privacyConsentBy');

                    $this->form->fill([
                        ...$patient->attributesToArray(),
                        'privacy_consent_summary' => $patient->privacy_consent_summary,
                    ]);

                    // El resumen del paciente es un widget Livewire anidado: se le
                    // avisa para que repinte la fecha y el usuario del consentimiento.
                    $this->dispatch('patient-record-updated', patientId: (int) $patient->getKey());
                    $this->dispatch('$refresh');
                }),
            Action::make('trazabilidadAuditada')
                ->label(__('sigcm.audit.contextual_title'))
                ->icon(Heroicon::OutlinedShieldCheck)
                ->color('gray')
                ->visible(fn (): bool => (Auth::user()?->can('viewAny', AuditEvent::class) ?? false)
                    || (Auth::user()?->can('create', MedicalConsultation::class) ?? false))
                ->modalHeading(__('sigcm.audit.contextual_heading'))
                ->modalWidth('5xl')
                ->modalSubmitAction(false)
                ->modalContent(function (): View {
                    $record = $this->getRecord();

                    return view('filament.components.contextual-audit-modal', [
                        'events' => $record instanceof Patient
                            ? app(AuditoriaContextualQuery::class)->forPatient($record)
                            : [],
                    ]);
                }),
        ];
    }
}
