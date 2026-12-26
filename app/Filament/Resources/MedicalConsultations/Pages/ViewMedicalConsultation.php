<?php

namespace App\Filament\Resources\MedicalConsultations\Pages;

use App\Enums\ConsultationStatus;
use App\Filament\Resources\MedicalConsultations\MedicalConsultationResource;
use App\Models\AuditEvent;
use App\Models\MedicalConsultation;
use App\Models\User;
use App\Queries\AuditoriaContextualQuery;
use App\Support\Audit\ClinicalAccess;
use App\Support\Audit\ClinicalCrossSiteAccess;
use App\Support\Clinical\ConsentActions;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;

class ViewMedicalConsultation extends ViewRecord
{
    protected static string $resource = MedicalConsultationResource::class;

    /**
     * La historia clínica es compartida entre sedes (P1-M). Si la consulta es
     * de otra sede, abrirla deja un evento `READ` en `audit_events`.
     */
    public function mount(int|string $record): void
    {
        parent::mount($record);

        $user = Auth::user();

        if ($user instanceof User && $this->getRecord() instanceof MedicalConsultation) {
            $consultation = $this->getRecord();
            ClinicalAccess::record($user, $consultation->patient_id, 'medical_consultations', $consultation->id);
            ClinicalCrossSiteAccess::recordIfCrossSite($user, $this->getRecord());
        }
    }

    protected function getHeaderActions(): array
    {
        /** @var MedicalConsultation $subject */
        $subject = $this->getRecord();

        return [
            ConsentActions::make($subject),
            Action::make('guardarBorrador')
                ->label(__('sigcm.consultation.actions.save_draft'))
                ->icon(Heroicon::OutlinedDocumentCheck)
                ->color('warning')
                ->visible(fn (MedicalConsultation $record): bool => $record->status === ConsultationStatus::Draft
                    && (Auth::user()?->can('update', $record) ?? false))
                ->action(function (MedicalConsultation $record): void {
                    $record->touch();
                    Notification::make()
                        ->title(__('sigcm.consultation.actions.draft_saved_ok'))
                        ->success()
                        ->send();
                }),
            MedicalConsultationResource::makeSignAction(),
            Action::make('imprimirConsulta')
                ->label(__('sigcm.clinical.print_consultation'))
                ->icon(Heroicon::OutlinedPrinter)
                ->color('gray')
                ->url(fn (MedicalConsultation $record): string => route('sigcm.print.consultation', $record))
                ->openUrlInNewTab(),
            Action::make('trazabilidadAuditada')
                ->label(__('sigcm.audit.contextual_title'))
                ->icon(Heroicon::OutlinedShieldCheck)
                ->color('gray')
                ->visible(fn (MedicalConsultation $record): bool => (Auth::user()?->can('viewAny', AuditEvent::class) ?? false)
                    || (Auth::user()?->can('create', MedicalConsultation::class) ?? false))
                ->modalHeading(__('sigcm.audit.contextual_heading'))
                ->modalWidth('5xl')
                ->modalSubmitAction(false)
                ->modalContent(fn (MedicalConsultation $record): View => view('filament.components.contextual-audit-modal', [
                    'events' => app(AuditoriaContextualQuery::class)->forConsultation($record),
                ])),
            EditAction::make(),
        ];
    }
}
