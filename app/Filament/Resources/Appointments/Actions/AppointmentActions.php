<?php

declare(strict_types=1);

namespace App\Filament\Resources\Appointments\Actions;

use App\Actions\Appointments\CancelarCita;
use App\Actions\Appointments\ListaDeEspera;
use App\Actions\Appointments\RegistrarLlegada;
use App\Actions\Appointments\ReprogramarCita;
use App\Data\Appointments\ReprogramarCitaData;
use App\Enums\AppointmentStatus;
use App\Filament\Resources\MedicalConsultations\MedicalConsultationResource;
use App\Models\Appointment;
use App\Models\MedicalConsultation;
use App\Models\Patient;
use App\Queries\PacienteDuplicadoQuery;
use App\Support\Database\PostgresErrorTranslator;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Throwable;
use Walter\Waitlist\Exceptions\WaitlistException;

/**
 * Acciones clínicas y de flujo de estado compartidas por las pantallas de citas.
 */
final class AppointmentActions
{
    public static function waitlist(): Action
    {
        return Action::make('listaEspera')
            ->label(__('espera.join'))
            ->icon(Heroicon::OutlinedQueueList)
            ->modalDescription(__('espera.description'))
            ->authorize(fn (Appointment $record): bool => app(ListaDeEspera::class)->puedeInscribir(Auth::user(), $record))
            ->schema([
                Select::make('patient_id')
                    ->label(__('sigcm.fields.patient'))
                    ->relationship('patient', 'first_names', fn ($query, Appointment $record) => $query
                        ->where('is_active', true)->whereKeyNot($record->patient_id)->orderBy('last_names'))
                    ->getOptionLabelFromRecordUsing(fn (Patient $record): string => app(PacienteDuplicadoQuery::class)->formatOptionLabel($record))
                    ->searchable(['first_names', 'last_names', 'document_number', 'phone'])
                    ->required(),
            ])
            ->fillForm(['patient_id' => null])
            ->action(function (Appointment $record, array $data): void {
                try {
                    app(ListaDeEspera::class)->inscribir(Auth::user(), $record, (int) $data['patient_id']);
                    Notification::make()->title(__('espera.joined'))->success()->send();
                } catch (InvalidArgumentException|WaitlistException $exception) {
                    Notification::make()->title($exception->getMessage())->warning()->send();
                }
            });
    }

    public static function attend(): Action
    {
        return Action::make('atenderConsulta')
            ->label(__('sigcm.actions.attend'))
            ->icon(Heroicon::OutlinedClipboardDocumentCheck)
            ->color('primary')
            ->visible(function (Appointment $record): bool {
                $user = Auth::user();

                return $record->medicalConsultation === null
                    && $record->currentStatus()->isActive()
                    && ! $record->isPastTolerance()
                    && $user !== null
                    && $user->can('update', $record)
                    && $user->can('create', MedicalConsultation::class);
            })
            ->authorize(fn (Appointment $record): bool => Auth::user()?->can('update', $record) ?? false)
            ->action(function (Appointment $record): mixed {
                if ($record->isPastTolerance()) {
                    Notification::make()
                        ->title(__('sigcm.schedule.errors.past_tolerance'))
                        ->danger()
                        ->persistent()
                        ->send();

                    return null;
                }

                if (in_array($record->status, [AppointmentStatus::Pending, AppointmentStatus::Confirmed], true)) {
                    $prepared = self::run(
                        fn (): Appointment => app(RegistrarLlegada::class)->handle($record, Auth::id()),
                        'No se pudo preparar la atención de la cita',
                    );

                    if (! $prepared) {
                        return null;
                    }
                }

                return redirect()->to(MedicalConsultationResource::getUrl('create', [
                    'appointment_id' => $record->id,
                ]));
            });
    }

    public static function viewConsultation(): Action
    {
        return Action::make('verConsulta')
            ->label(__('sigcm.fields.consultation'))
            ->icon(Heroicon::OutlinedDocumentText)
            ->color('success')
            ->visible(fn (Appointment $record): bool => $record->medicalConsultation instanceof MedicalConsultation
                && (Auth::user()?->can('view', $record->medicalConsultation) ?? false))
            ->url(fn (Appointment $record): ?string => $record->medicalConsultation instanceof MedicalConsultation
                ? MedicalConsultationResource::getUrl('view', ['record' => $record->medicalConsultation])
                : null);
    }

    public static function cancel(): Action
    {
        return Action::make('cancelarCita')
            ->label(__('sigcm.actions.cancel'))
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->requiresConfirmation()
            ->visible(fn (Appointment $record): bool => $record->currentStatus()->isActive())
            ->authorize(fn (Appointment $record): bool => Auth::user()?->can('update', $record) ?? false)
            ->schema([
                Textarea::make('reason')
                    ->label(__('sigcm.fields.cancellation_reason'))
                    ->rows(2)
                    ->required()
                    ->maxLength(300),
            ])
            ->action(function (Appointment $record, array $data): void {
                self::run(
                    fn (): Appointment => app(CancelarCita::class)->handle(
                        appointment: $record,
                        actorUserId: Auth::id(),
                        reason: (string) $data['reason'],
                    ),
                    __('sigcm.schedule.cancel_error'),
                    __('sigcm.schedule.cancelled_ok'),
                );
            });
    }

    public static function reschedule(): Action
    {
        return Action::make('reprogramar')
            ->label(__('sigcm.actions.reschedule'))
            ->icon(Heroicon::OutlinedCalendarDays)
            ->color('warning')
            ->visible(fn (Appointment $record): bool => ! $record->currentStatus()->isTerminal())
            ->authorize(fn (Appointment $record): bool => Auth::user()?->can('update', $record) ?? false)
            ->modalHeading(__('sigcm.actions.reschedule'))
            ->modalDescription(__('sigcm.schedule.form.schedule_readonly'))
            ->fillForm(fn (Appointment $record): array => [
                'new_start' => $record->starts_at,
                'new_end' => $record->ends_at,
            ])
            ->schema([
                DateTimePicker::make('new_start')
                    ->label(__('sigcm.fields.new_starts_at'))
                    ->seconds(false)
                    ->required(),
                DateTimePicker::make('new_end')
                    ->label(__('sigcm.fields.new_ends_at'))
                    ->seconds(false)
                    ->after('new_start')
                    ->required(),
                TextInput::make('reason')
                    ->label(__('sigcm.fields.reschedule_reason'))
                    ->required()
                    ->maxLength(300),
            ])
            ->action(function (Appointment $record, array $data): void {
                self::run(
                    fn (): Appointment => app(ReprogramarCita::class)->handle(
                        appointment: $record,
                        actorUserId: Auth::id(),
                        data: new ReprogramarCitaData(
                            newStart: (string) $data['new_start'],
                            newEnd: (string) $data['new_end'],
                            reason: (string) $data['reason'],
                        ),
                    ),
                    __('sigcm.schedule.reschedule_error'),
                    __('sigcm.schedule.rescheduled_ok'),
                );
            });
    }

    /**
     * @param  callable(): mixed  $callback
     */
    private static function run(callable $callback, string $errorTitle, ?string $successTitle = null): bool
    {
        try {
            $callback();

            if ($successTitle !== null) {
                Notification::make()->title($successTitle)->success()->send();
            }

            return true;
        } catch (Throwable $exception) {
            Notification::make()
                ->title($errorTitle)
                ->body(app(PostgresErrorTranslator::class)->message($exception))
                ->danger()
                ->persistent()
                ->send();

            return false;
        }
    }
}
