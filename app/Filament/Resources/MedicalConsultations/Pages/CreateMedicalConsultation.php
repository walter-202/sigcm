<?php

namespace App\Filament\Resources\MedicalConsultations\Pages;

use App\Actions\Clinical\RegistrarYFirmarConsulta;
use App\Enums\ConsultationStatus;
use App\Filament\Resources\MedicalConsultations\MedicalConsultationResource;
use App\Filament\Resources\MedicalConsultations\Schemas\MedicalConsultationForm;
use App\Models\Appointment;
use App\Models\MedicalConsultation;
use App\Policies\MedicalConsultationPolicy;
use App\Support\Database\PostgresErrorTranslator;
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

    /**
     * Una cita de otro médico no se abre ni se precarga: el formulario llegaba
     * con «CITA-#21 · paciente» de otra agenda y solo fallaba al guardar.
     */
    public function mount(): void
    {
        parent::mount();

        $appointmentId = request()->integer('appointment_id') ?: null;

        if ($appointmentId === null) {
            return;
        }

        $appointment = Appointment::query()->find($appointmentId);

        if (! $appointment instanceof Appointment) {
            abort(404);
        }

        if (! (Auth::user()?->can('update', $appointment) ?? false)) {
            abort(403);
        }
    }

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
                ->action(function (array $data, RegistrarYFirmarConsulta $registrarYFirmar): void {
                    $formState = $this->form->getState();
                    $formState['doctor_id'] = $this->resolveAttendingDoctorId($formState);

                    try {
                        $registrarYFirmar->handle([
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
                            ->body(app(PostgresErrorTranslator::class)->message($exception))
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
     * Además valida que la cita de origen sea del médico que atiende: un médico
     * no puede abrir la consulta de una cita ajena ni cambiando el
     * `appointment_id` a mano.
     *
     * @param  array<string, mixed>  $data
     */
    private function resolveAttendingDoctorId(array $data): int
    {
        $currentDoctorId = MedicalConsultationForm::currentDoctorId();

        $appointmentId = filled($data['appointment_id'] ?? null) ? (int) $data['appointment_id'] : null;
        $appointment = $appointmentId !== null ? Appointment::query()->find($appointmentId) : null;

        if ($appointment instanceof Appointment) {
            $this->assertAppointmentIsOwn($appointment, $currentDoctorId);
        }

        if ($currentDoctorId !== null) {
            return $currentDoctorId;
        }

        $requested = (int) ($data['doctor_id'] ?? 0);

        if ($requested > 0) {
            return $requested;
        }

        $appointmentDoctorId = $appointment?->getAttribute('doctor_id');

        if (filled($appointmentDoctorId)) {
            return (int) $appointmentDoctorId;
        }

        throw ValidationException::withMessages([
            'data.doctor_id' => __('sigcm.consultation.errors.doctor_required'),
        ]);
    }

    /**
     * Un médico solo abre la consulta de una cita suya. Quien firma a nombre de
     * otro médico (super_admin con el permiso delegado) queda fuera de la regla.
     *
     * @throws ValidationException
     */
    private function assertAppointmentIsOwn(Appointment $appointment, ?int $currentDoctorId): void
    {
        if ($currentDoctorId === null) {
            return;
        }

        if (MedicalConsultationPolicy::hasSignOnBehalfPermission(Auth::user())) {
            return;
        }

        if ((int) $appointment->getAttribute('doctor_id') === $currentDoctorId) {
            return;
        }

        throw ValidationException::withMessages([
            'data.appointment_id' => __('sigcm.consultation.errors.appointment_not_own'),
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
                ->body(app(PostgresErrorTranslator::class)->message($exception))
                ->danger()
                ->persistent()
                ->send();

            $this->halt();
            throw $exception;
        }
    }
}
