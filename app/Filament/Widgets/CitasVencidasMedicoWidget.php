<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Actions\Appointments\CorregirEstadoCita;
use App\Actions\Appointments\ReprogramarCitaVencida;
use App\Data\Appointments\ReprogramarCitaData;
use App\Enums\AppointmentStatus;
use App\Filament\Resources\MedicalConsultations\MedicalConsultationResource;
use App\Filament\Resources\Patients\PatientResource;
use App\Models\Appointment;
use App\Models\MedicalConsultation;
use App\Queries\EscritorioMedicoQuery;
use App\Support\Database\PostgresErrorTranslator;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * Citas vencidas del médico que siguen sin regularizar (#9, #22).
 */
class CitasVencidasMedicoWidget extends TableWidget
{
    protected static ?int $sort = -1;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return app(EscritorioMedicoQuery::class)->doctorIdFor(Auth::user()) !== null;
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(function (): Builder {
                $doctorId = app(EscritorioMedicoQuery::class)->doctorIdFor(Auth::user());

                return $doctorId !== null
                    ? app(EscritorioMedicoQuery::class)->expiredAppointments($doctorId)
                    : Appointment::query()->whereKey(-1);
            })
            ->heading(__('sigcm.medico_dashboard.expired.heading'))
            ->description(__('sigcm.medico_dashboard.expired.description'))
            ->poll('30s')
            ->stackedOnMobile()
            ->columns([
                TextColumn::make('starts_at')
                    ->label(__('sigcm.fields.starts_at'))
                    ->dateTime(),
                TextColumn::make('patient.full_name')
                    ->label(__('sigcm.fields.patient'))
                    ->color('primary')
                    ->url(fn (Appointment $record): string => PatientResource::getUrl('view', ['record' => $record->patient_id])),
                TextColumn::make('reason')
                    ->label(__('sigcm.fields.reason'))
                    ->limit(60)
                    ->wrap()
                    ->placeholder('-'),
                TextColumn::make('status')
                    ->label(__('sigcm.fields.status'))
                    ->badge(),
            ])
            ->recordActions([
                Action::make('completarConConsulta')
                    ->label(__('sigcm.medico_dashboard.actions.complete_with_consultation'))
                    ->icon(Heroicon::OutlinedClipboardDocumentCheck)
                    ->color('primary')
                    ->visible(function (Appointment $record): bool {
                        $user = Auth::user();

                        return $record->isExpired()
                            && $user !== null
                            && $user->can('update', $record)
                            && $user->can('create', MedicalConsultation::class);
                    })
                    ->authorize(fn (Appointment $record): bool => Auth::user()?->can('update', $record) ?? false)
                    ->modalHeading(__('sigcm.medico_dashboard.actions.complete_with_consultation'))
                    ->modalDescription(__('sigcm.schedule.form.correct_status_desc'))
                    ->schema([
                        Textarea::make('reason')
                            ->label(__('sigcm.schedule.form.correct_status_reason'))
                            ->rows(2)
                            ->required()
                            ->maxLength(300),
                    ])
                    ->action(function (Appointment $record, array $data): mixed {
                        try {
                            app(CorregirEstadoCita::class)->handle(
                                appointment: $record,
                                actorUserId: Auth::id(),
                                targetStatus: AppointmentStatus::CheckedIn,
                                reason: (string) $data['reason'],
                            );

                            return redirect()->to(MedicalConsultationResource::getUrl('create', [
                                'appointment_id' => $record->id,
                            ]));
                        } catch (Throwable $exception) {
                            self::notifyError(__('sigcm.schedule.form.corrected_error'), $exception);

                            return null;
                        }
                    }),
                Action::make('marcarNoAsistio')
                    ->label(__('sigcm.actions.no_show'))
                    ->icon(Heroicon::OutlinedUserMinus)
                    ->color('gray')
                    ->visible(fn (Appointment $record): bool => $record->isExpired()
                        && (Auth::user()?->can('update', $record) ?? false))
                    ->authorize(fn (Appointment $record): bool => Auth::user()?->can('update', $record) ?? false)
                    ->modalHeading(__('sigcm.actions.no_show'))
                    ->modalDescription(__('sigcm.schedule.form.correct_status_desc'))
                    ->schema([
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
                                targetStatus: AppointmentStatus::NoShow,
                                reason: (string) $data['reason'],
                            );

                            Notification::make()
                                ->title(__('sigcm.schedule.no_show_ok'))
                                ->success()
                                ->send();
                        } catch (Throwable $exception) {
                            self::notifyError(__('sigcm.schedule.form.corrected_error'), $exception);
                        }
                    }),
                Action::make('reprogramarVencida')
                    ->label(__('sigcm.actions.reschedule'))
                    ->icon(Heroicon::OutlinedCalendarDays)
                    ->color('warning')
                    ->visible(fn (Appointment $record): bool => $record->isExpired()
                        && (Auth::user()?->can('update', $record) ?? false))
                    ->authorize(fn (Appointment $record): bool => Auth::user()?->can('update', $record) ?? false)
                    ->modalHeading(__('sigcm.actions.reschedule'))
                    ->modalDescription(__('sigcm.schedule.form.correct_status_desc'))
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
                        try {
                            app(ReprogramarCitaVencida::class)->handle(
                                appointment: $record,
                                actorUserId: Auth::id(),
                                data: new ReprogramarCitaData(
                                    newStart: (string) $data['new_start'],
                                    newEnd: (string) $data['new_end'],
                                    reason: (string) $data['reason'],
                                ),
                            );

                            Notification::make()
                                ->title(__('sigcm.schedule.rescheduled_ok'))
                                ->success()
                                ->send();
                        } catch (Throwable $exception) {
                            self::notifyError(__('sigcm.schedule.reschedule_error'), $exception);
                        }
                    }),
            ])
            ->emptyStateHeading(__('sigcm.medico_dashboard.expired.empty_heading'))
            ->emptyStateDescription(__('sigcm.medico_dashboard.expired.empty_description'));
    }

    private static function notifyError(string $title, Throwable $exception): void
    {
        Notification::make()
            ->title($title)
            ->body(app(PostgresErrorTranslator::class)->message($exception))
            ->danger()
            ->persistent()
            ->send();
    }
}
