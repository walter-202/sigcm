<?php

namespace App\Filament\Resources\MedicalConsultations\Pages;

use App\Actions\Clinical\SincronizarImcConsulta;
use App\Filament\Resources\MedicalConsultations\MedicalConsultationResource;
use App\Models\MedicalConsultation;
use App\Support\Clinical\ConsultationDoctorGuard;
use App\Support\Database\PostgresErrorTranslator;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;

class EditMedicalConsultation extends EditRecord
{
    protected static string $resource = MedicalConsultationResource::class;

    protected ?bool $hasUnsavedDataChangesAlert = true;

    protected function getSaveFormAction(): Action
    {
        return parent::getSaveFormAction()
            ->label(__('sigcm.consultation.actions.save_draft'));
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return __('sigcm.consultation.actions.draft_saved_ok');
    }

    protected function getHeaderActions(): array
    {
        return [
            MedicalConsultationResource::makeSignAction(),
            ViewAction::make(),
            DeleteAction::make(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data['doctor_id'] = ConsultationDoctorGuard::resolveAttendingDoctorId($data);

        return $data;
    }

    protected function afterSave(): void
    {
        if ($this->record instanceof MedicalConsultation) {
            app(SincronizarImcConsulta::class)->handle($this->record);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            return parent::handleRecordUpdate($record, $data);
        } catch (QueryException $exception) {
            Notification::make()
                ->title(__('sigcm.ui.notifications.integrity_error_consultation'))
                ->body(app(PostgresErrorTranslator::class)->message($exception))
                ->danger()
                ->persistent()
                ->send();

            $this->halt();
            throw $exception;
        }
    }
}
