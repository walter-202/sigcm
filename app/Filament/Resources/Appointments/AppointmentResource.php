<?php

namespace App\Filament\Resources\Appointments;

use App\Actions\Appointments\CancelarCita;
use App\Actions\Appointments\RegistrarLlegada;
use App\Actions\Appointments\ReprogramarCita;
use App\Data\Appointments\ReprogramarCitaData;
use App\Enums\AppointmentStatus;
use App\Enums\NavigationGroup;
use App\Filament\Resources\Appointments\Pages\CreateAppointment;
use App\Filament\Resources\Appointments\Pages\EditAppointment;
use App\Filament\Resources\Appointments\Pages\ListAppointments;
use App\Filament\Resources\Appointments\Pages\ViewAppointment;
use App\Filament\Resources\Appointments\RelationManagers\ReschedulesRelationManager;
use App\Filament\Resources\Appointments\Schemas\AppointmentForm;
use App\Filament\Resources\Appointments\Schemas\AppointmentInfolist;
use App\Filament\Resources\Appointments\Tables\AppointmentsTable;
use App\Filament\Resources\MedicalConsultations\MedicalConsultationResource;
use App\Models\Appointment;
use App\Models\MedicalConsultation;
use App\Models\Scopes\SiteScope;
use App\Support\Appointments\AppointmentScope;
use App\Support\Cobros\ChargeShortcutAction;
use App\Support\Database\PostgresErrorTranslator;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Throwable;
use UnitEnum;

class AppointmentResource extends Resource
{
    protected static ?string $model = Appointment::class;

    protected static bool $shouldRegisterNavigation = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDateRange;

    protected static ?string $modelLabel = null;

    protected static ?string $pluralModelLabel = null;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return NavigationGroup::Agenda;
    }

    public static function getModelLabel(): string
    {
        return __('panel.resources.appointment');
    }

    public static function getPluralModelLabel(): string
    {
        return __('panel.resources.appointments');
    }

    protected static ?int $navigationSort = 4;

    public static function getNavigationLabel(): string
    {
        return __('sigcm.nav.appointments');
    }

    public static function getEloquentQuery(): Builder
    {
        // Un médico ve solo sus citas (decisión P1-D): ni listado ni búsqueda
        // global le muestran la agenda de otro.
        return AppointmentScope::apply(
            parent::getEloquentQuery()
                ->with([
                    'patient',
                    'doctor',
                    'medicalConsultation',
                    'createdByUser',
                ]),
        );
    }

    /**
     * La búsqueda por URL resuelve sin el scope de sede para que una cita de otra
     * sede devuelva 403 desde la Policy en lugar de un 404 indistinguible de
     * «no existe». El listado sí queda acotado por `getEloquentQuery()`.
     */
    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return parent::getRecordRouteBindingEloquentQuery()->withoutGlobalScope(SiteScope::class);
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return AppointmentForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return AppointmentInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return AppointmentsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            ReschedulesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAppointments::route('/'),
            'create' => CreateAppointment::route('/create'),
            'view' => ViewAppointment::route('/{record}'),
            'edit' => EditAppointment::route('/{record}/edit'),
        ];
    }

    /**
     * «Cobrar»: abre el cobro pendiente de la cita, si existe.
     */
    public static function makeChargeAction(): Action
    {
        return ChargeShortcutAction::forAppointment();
    }

    /**
     * Inicia o continúa la consulta médica vinculada a una cita vigente.
     */
    public static function makeAttendAction(): Action
    {
        return Action::make('atenderConsulta')
            ->label(__('sigcm.actions.attend'))
            ->icon(Heroicon::OutlinedClipboardDocumentCheck)
            ->color('primary')
            ->visible(fn (Appointment $record): bool => $record->medicalConsultation === null
                && $record->currentStatus()->isActive()
                && ! $record->isPastTolerance()
                && (bool) Auth::user()?->can('update', $record)
                && Auth::user()->can('create', MedicalConsultation::class))
            ->authorize(fn (Appointment $record): bool => (bool) Auth::user()?->can('update', $record))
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
                    try {
                        app(RegistrarLlegada::class)->handle($record, Auth::id());
                    } catch (Throwable $exception) {
                        Notification::make()
                            ->title('No se pudo preparar la atención de la cita')
                            ->body(app(PostgresErrorTranslator::class)->message($exception))
                            ->danger()
                            ->persistent()
                            ->send();

                        return null;
                    }
                }

                return redirect()->to(MedicalConsultationResource::getUrl('create', [
                    'appointment_id' => $record->id,
                ]));
            });
    }

    /**
     * Enlace directo hacia la consulta médica ya registrada dentro de la cita.
     */
    public static function makeViewConsultationAction(): Action
    {
        return Action::make('verConsulta')
            ->label(__('sigcm.fields.consultation'))
            ->icon(Heroicon::OutlinedDocumentText)
            ->color('success')
            ->visible(fn (Appointment $record): bool => $record->medicalConsultation !== null
                && (Auth::user()?->can('view', $record->medicalConsultation) ?? false))
            ->url(fn (Appointment $record): ?string => $record->medicalConsultation !== null
                ? MedicalConsultationResource::getUrl('view', ['record' => $record->medicalConsultation])
                : null);
    }

    /**
     * Cancela la cita exigiendo y guardando el motivo (misma regla que la agenda).
     */
    public static function makeCancelAction(): Action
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
                try {
                    app(CancelarCita::class)->handle(
                        appointment: $record,
                        actorUserId: Auth::id(),
                        reason: (string) $data['reason'],
                    );

                    Notification::make()
                        ->title(__('sigcm.schedule.cancelled_ok'))
                        ->success()
                        ->send();
                } catch (Throwable $exception) {
                    Notification::make()
                        ->title(__('sigcm.schedule.cancel_error'))
                        ->body(app(PostgresErrorTranslator::class)->message($exception))
                        ->danger()
                        ->persistent()
                        ->send();
                }
            });
    }

    /**
     * Acción compartida para reprogramar citas mediante sp_reprogramar_cita_segura.
     */
    public static function makeRescheduleAction(): Action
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
                try {
                    app(ReprogramarCita::class)->handle(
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
                    Notification::make()
                        ->title(__('sigcm.schedule.reschedule_error'))
                        ->body(app(PostgresErrorTranslator::class)->message($exception))
                        ->danger()
                        ->persistent()
                        ->send();
                }
            });
    }
}
