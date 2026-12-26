<?php

declare(strict_types=1);

namespace App\Filament\Resources\Appointments\Pages;

use App\Actions\Appointments\CorregirEstadoCita;
use App\Actions\Cobros\SincronizarCobroDeCita;
use App\Enums\AppointmentStatus;
use App\Filament\Resources\Appointments\AppointmentResource;
use App\Models\Appointment;
use App\Support\Appointments\AppointmentStatusPolicy;
use App\Support\Appointments\DisponibilidadAgenda;
use App\Support\Database\PostgresErrorTranslator;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Throwable;
use Walter\Cobros\Enums\PaymentStatus;

class EditAppointment extends EditRecord
{
    protected static string $resource = AppointmentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            AppointmentResource::makeChargeAction(),
            AppointmentResource::makeRescheduleAction(),
            AppointmentResource::makeCancelAction(),
            $this->makeCorrectStatusAction(),
            ViewAction::make(),
        ];
    }

    /**
     * El formulario genérico nunca mueve el horario ni revive estados: el estado
     * solo cambia por las acciones del flujo y el horario solo por Reprogramar.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        unset($data['status'], $data['starts_at'], $data['ends_at'], $data['created_by_user_id'], $data['cancellation_reason']);

        $appointment = $this->getRecord();

        if ($appointment instanceof Appointment && isset($data['doctor_id'])
            && (int) $data['doctor_id'] !== (int) $appointment->getOriginal('doctor_id')) {
            try {
                app(DisponibilidadAgenda::class)->ensureBookable(
                    (int) $data['doctor_id'],
                    (int) $appointment->getOriginal('site_id'),
                    $appointment->getOriginal('starts_at'),
                    $appointment->getOriginal('ends_at'),
                );
            } catch (\InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['data.doctor_id' => $exception->getMessage()]);
            }
        }

        if ($appointment instanceof Appointment && $this->serviceChanged($appointment, $data)) {
            // F7: si el cobro ya tiene dinero cobrado o en vuelo, el servicio no
            // se puede cambiar: la cita y su cobro quedarían descuadrados. Se
            // rechaza **antes** de guardar, con un único mensaje.
            $charge = app(SincronizarCobroDeCita::class)->chargeFor($appointment);

            if ($charge !== null && $charge->payments()->whereIn('status', [
                PaymentStatus::Completed->value,
                PaymentStatus::Processing->value,
                PaymentStatus::PendingVerification->value,
                PaymentStatus::RequiresReview->value,
            ])->exists()) {
                throw ValidationException::withMessages([
                    'data.service_id' => __('caja.errors.service_change_blocked_by_payments'),
                ]);
            }
        }

        return $data;
    }

    /**
     * ¿El formulario cambia el servicio de la cita?
     *
     * @param  array<string, mixed>  $data
     */
    private function serviceChanged(Appointment $appointment, array $data): bool
    {
        if (! array_key_exists('service_id', $data)) {
            return false;
        }

        // Filament ya aplicó el formulario al modelo en memoria, así que el
        // valor previo hay que leerlo del original (no de `getAttribute`).
        $previous = $appointment->getOriginal('service_id');

        return (string) ($data['service_id'] ?? '') !== (string) ($previous ?? '');
    }

    protected function makeCorrectStatusAction(): Action
    {
        return Action::make('corregirEstado')
            ->label(__('sigcm.schedule.form.correct_status'))
            ->icon(Heroicon::OutlinedArrowPathRoundedSquare)
            ->color('warning')
            ->visible(fn (Appointment $record): bool => (new AppointmentStatusPolicy)->correctionsFrom($record->currentStatus()) !== [])
            ->modalHeading(__('sigcm.schedule.form.correct_status_heading'))
            ->modalDescription(__('sigcm.schedule.form.correct_status_desc'))
            ->fillForm(fn (): array => ['status' => null, 'reason' => null])
            ->schema([
                Select::make('status')
                    ->label(__('sigcm.fields.status'))
                    ->options(fn (Appointment $record): array => (new AppointmentStatusPolicy)->correctionOptions($record))
                    ->required(),
                Textarea::make('reason')
                    ->label(__('sigcm.schedule.form.correct_status_reason'))
                    ->rows(2)
                    ->required()
                    ->maxLength(300),
            ])
            ->action(function (Appointment $record, array $data): void {
                try {
                    app(CorregirEstadoCita::class)->handle(
                        appointment: $record,
                        actorUserId: Auth::id(),
                        targetStatus: AppointmentStatus::from((string) $data['status']),
                        reason: (string) $data['reason'],
                    );

                    Notification::make()
                        ->title(__('sigcm.schedule.form.corrected_ok'))
                        ->success()
                        ->send();

                    $this->refreshFormData(['status', 'cancellation_reason']);
                } catch (Throwable $exception) {
                    Notification::make()
                        ->title(__('sigcm.schedule.form.corrected_error'))
                        ->body(app(PostgresErrorTranslator::class)->message($exception))
                        ->danger()
                        ->persistent()
                        ->send();
                }
            });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            $updated = parent::handleRecordUpdate($record, $data);

            // P0-C (opción B): el servicio sigue siendo opcional al reservar,
            // pero si se agrega o cambia al editar la cita, el cobro se crea o
            // recalcula con el precio vigente de la sede.
            if ($updated instanceof Appointment && $updated->getAttribute('service_id') !== null) {
                try {
                    app(SincronizarCobroDeCita::class)->execute($updated);
                } catch (Throwable $chargeException) {
                    Notification::make()
                        ->title(__('caja.messages.charge_sync_error'))
                        ->body(app(PostgresErrorTranslator::class)->message($chargeException))
                        ->warning()
                        ->persistent()
                        ->send();
                }
            }

            return $updated;
        } catch (QueryException $exception) {
            Notification::make()
                ->title('Error de integridad en agenda')
                ->body(app(PostgresErrorTranslator::class)->message($exception))
                ->danger()
                ->persistent()
                ->send();

            $this->halt();
            throw $exception;
        }
    }
}
