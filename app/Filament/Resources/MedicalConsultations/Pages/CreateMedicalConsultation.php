<?php

namespace App\Filament\Resources\MedicalConsultations\Pages;

use App\Enums\ConsultationStatus;
use App\Filament\Resources\MedicalConsultations\MedicalConsultationResource;
use App\Filament\Resources\MedicalConsultations\Schemas\MedicalConsultationForm;
use App\Models\Appointment;
use App\Models\MedicalConsultation;
use App\Services\SigcmDatabaseService;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Throwable;

class CreateMedicalConsultation extends CreateRecord
{
    protected static string $resource = MedicalConsultationResource::class;

    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()
            ->label(__('sigcm.consultation.actions.save_draft'));
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return __('sigcm.consultation.actions.draft_saved_ok');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('registrarYFirmarAhora')
                ->label(__('sigcm.consultation.actions.sign_now'))
                ->icon(Heroicon::OutlinedShieldCheck)
                ->color('success')
                ->modalDescription(__('sigcm.consultation.actions.sign_now_warning'))
                ->modalSubmitActionLabel(__('sigcm.consultation.actions.sign_now_confirm'))
                ->schema([
                    TextInput::make('episode_title')
                        ->label(__('sigcm.fields.episode_title'))
                        ->default(__('sigcm.ui.defaults.episode_title'))
                        ->required()
                        ->maxLength(180),
                ])
                ->beforeFormFilled(function (): void {
                    $this->form->validate();
                })
                ->action(function (array $data, SigcmDatabaseService $service): void {
                    $formState = $this->form->getState();
                    $formState['doctor_id'] = $this->resolveAttendingDoctorId($formState);

                    try {
                        $service->registrarYFirmarConsultaSegura([
                            ...$formState,
                            'episode_title' => $data['episode_title'] ?? __('sigcm.ui.defaults.episode_title'),
                        ], Auth::id());

                        Notification::make()
                            ->title(__('sigcm.ui.notifications.consultation_signed'))
                            ->success()
                            ->send();

                        $latest = MedicalConsultation::query()
                            ->where('patient_id', $formState['patient_id'])
                            ->orderByDesc('id')
                            ->first();

                        $this->redirect($latest
                            ? MedicalConsultationResource::getUrl('view', ['record' => $latest])
                            : MedicalConsultationResource::getUrl('index'));
                    } catch (Throwable $exception) {
                        Notification::make()
                            ->title(__('sigcm.ui.notifications.consultation_sign_failed'))
                            ->body($service->formatDatabaseException($exception))
                            ->danger()
                            ->persistent()
                            ->send();
                    }
                }),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['status'] = ConsultationStatus::Draft->value;
        $data['signed_at'] = null;
        $data['doctor_id'] = $this->resolveAttendingDoctorId($data);

        return $data;
    }

    /**
     * Fija el médico de la consulta en el servidor: el perfil del usuario
     * conectado manda sobre cualquier `doctor_id` enviado por Livewire.
     *
     * @param  array<string, mixed>  $data
     */
    private function resolveAttendingDoctorId(array $data): int
    {
        $currentDoctorId = MedicalConsultationForm::currentDoctorId();

        if ($currentDoctorId !== null) {
            return $currentDoctorId;
        }

        $requested = (int) ($data['doctor_id'] ?? 0);

        if ($requested > 0) {
            return $requested;
        }

        $appointmentDoctorId = filled($data['appointment_id'] ?? null)
            ? Appointment::query()->whereKey($data['appointment_id'])->value('doctor_id')
            : null;

        if (filled($appointmentDoctorId)) {
            return (int) $appointmentDoctorId;
        }

        throw ValidationException::withMessages([
            'data.doctor_id' => __('sigcm.consultation.errors.doctor_required'),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        try {
            return parent::handleRecordCreation($data);
        } catch (QueryException $exception) {
            Notification::make()
                ->title(__('sigcm.ui.notifications.integrity_error_consultation'))
                ->body(app(SigcmDatabaseService::class)->formatDatabaseException($exception))
                ->danger()
                ->persistent()
                ->send();

            $this->halt();
            throw $exception;
        }
    }
}
