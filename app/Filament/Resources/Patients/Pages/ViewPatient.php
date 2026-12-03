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
use App\Services\SigcmDatabaseService;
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
        return [
            EditAction::make(),
            Action::make('nuevaCita')
                ->label(__('sigcm.actions.new_appointment'))
                ->icon(Heroicon::OutlinedCalendarDays)
                ->color('info')
                ->visible(fn (): bool => Auth::user()?->can('create', Appointment::class) ?? false)
                ->url(fn (): string => AppointmentResource::getUrl('create', [
                    'patient_id' => $this->getRecord()->getKey(),
                ])),
            Action::make('nuevaConsulta')
                ->label(__('sigcm.actions.new_consultation'))
                ->icon(Heroicon::OutlinedClipboardDocumentCheck)
                ->color('primary')
                ->visible(fn (): bool => Auth::user()?->can('create', MedicalConsultation::class) ?? false)
                ->url(fn (): string => MedicalConsultationResource::getUrl('create', [
                    'patient_id' => $this->getRecord()->getKey(),
                ])),
            Action::make('registrarConsentimiento')
                ->label(__('sigcm.patients.consent.action'))
                ->icon(Heroicon::OutlinedShieldCheck)
                ->color('gray')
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

                    // Recarga el registro para que la cabecera, el resumen y el
                    // formulario reflejen el consentimiento sin recargar la página.
                    $this->record = $patient->refresh();
                    $this->refreshFormData(['privacy_consent_summary']);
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
                ->modalContent(fn (): View => view('filament.components.contextual-audit-modal', [
                    'events' => app(SigcmDatabaseService::class)->getContextualAuditEventsForPatient($this->getRecord()),
                ])),
        ];
    }
}
