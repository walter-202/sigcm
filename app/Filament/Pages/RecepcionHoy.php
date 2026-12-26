<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Actions\Appointments\ConfirmarCita;
use App\Actions\Appointments\CorregirEstadoCita;
use App\Actions\Appointments\MarcarNoAsistio;
use App\Actions\Appointments\RegistrarLlegada;
use App\Enums\AppointmentStatus;
use App\Enums\NavigationGroup;
use App\Filament\Resources\Appointments\AppointmentResource;
use App\Filament\Resources\CashSessions\CashSessionResource;
use App\Filament\Resources\Patients\PatientResource;
use App\Models\Appointment;
use App\Models\CashSession;
use App\Models\Doctor;
use App\Queries\RecepcionHoyQuery;
use App\Support\Appointments\AppointmentStatusPolicy;
use App\Support\Database\PostgresErrorTranslator;
use App\Support\Sites\ClinicTimezone;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Throwable;
use UnitEnum;

/**
 * Pantalla operativa diaria de recepción con check-in en un clic (#19).
 */
class RecepcionHoy extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'recepcion-hoy';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQueueList;

    protected static ?int $navigationSort = 0;

    protected string $view = 'filament.pages.recepcion-hoy';

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return NavigationGroup::Agenda;
    }

    public static function getNavigationLabel(): string
    {
        return __('sigcm.reception_today.nav');
    }

    public function getTitle(): string
    {
        return __('sigcm.reception_today.title');
    }

    public function getSubheading(): ?string
    {
        return __('sigcm.reception_today.subtitle');
    }

    public static function canAccess(): bool
    {
        return app(RecepcionHoyQuery::class)->canAccess(Auth::user());
    }

    public static function getNavigationBadge(): ?string
    {
        $count = app(RecepcionHoyQuery::class)->checkedInCountToday();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'primary';
    }

    public static function getNavigationBadgeTooltip(): string|Htmlable|null
    {
        return __('sigcm.reception_today.badge_tooltip', app(RecepcionHoyQuery::class)->countsToday());
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('agendaMedica')
                ->label(__('sigcm.reception_today.actions.go_agenda'))
                ->icon(Heroicon::OutlinedCalendarDateRange)
                ->color('gray')
                ->visible(fn (): bool => Auth::user()?->can('viewAny', Appointment::class) ?? false)
                ->url(fn (): string => AgendaMedicaPage::getUrl()),
            Action::make('irCaja')
                ->label(__('sigcm.reception_today.actions.go_cash'))
                ->icon(Heroicon::OutlinedInboxStack)
                ->color('gray')
                ->visible(fn (): bool => Auth::user()?->can('viewAny', CashSession::class) ?? false)
                ->url(fn (): string => CashSessionResource::getUrl('index')),
            Action::make('nuevaCita')
                ->label(__('sigcm.actions.new_appointment'))
                ->icon(Heroicon::OutlinedPlus)
                ->color('primary')
                ->visible(fn (): bool => Auth::user()?->can('create', Appointment::class) ?? false)
                ->url(fn (): string => AppointmentResource::getUrl('create')),
        ];
    }

    public function showQueue(string $status): void
    {
        abort_unless(static::canAccess() && in_array($status, [
            AppointmentStatus::CheckedIn->value, AppointmentStatus::Expired->value,
        ], true), 403);

        // El indicador representa toda la sede, incluso si había una búsqueda anterior.
        $active = ($this->tableFilters['status']['value'] ?? null) === $status;
        $this->tableSearch = '';
        $this->tableFilters = ['status' => ['value' => $active ? null : $status]];
        $this->updatedTableFilters();
    }

    private function queueLink(AppointmentStatus $status): Action
    {
        return Action::make('queue_'.$status->value)
            ->link()
            ->label(fn (): string => ($this->tableFilters['status']['value'] ?? null) === $status->value
                ? __('sigcm.reception_today.show_all')
                : __('sigcm.reception_today.show_queue', ['status' => $status->getLabel()]))
            ->action(fn () => $this->showQueue($status->value));
    }

    public function summarySchema(Schema $schema): Schema
    {
        $counts = app(RecepcionHoyQuery::class)->countsToday();

        return $schema
            ->components([
                Grid::make(['default' => 1, 'sm' => 2])
                    ->schema([
                        Section::make()
                            ->compact()
                            ->footerActions([$this->queueLink(AppointmentStatus::CheckedIn)])
                            ->schema([
                                TextEntry::make('in_room_count')
                                    ->label(__('sigcm.reception_today.counters.in_room'))
                                    ->icon(Heroicon::OutlinedCheckBadge)
                                    ->badge()
                                    ->color('primary')
                                    ->inlineLabel()
                                    ->state(fn (): int => $counts['in_room']),
                            ]),
                        Section::make()
                            ->compact()
                            ->footerActions([$this->queueLink(AppointmentStatus::Expired)])
                            ->schema([
                                TextEntry::make('expired_today_count')
                                    ->label(__('sigcm.reception_today.counters.expired_today'))
                                    ->icon(Heroicon::OutlinedExclamationTriangle)
                                    ->badge()
                                    ->color(fn (): string => $counts['expired'] > 0 ? 'warning' : 'gray')
                                    ->inlineLabel()
                                    ->state(fn (): int => $counts['expired']),
                            ]),
                    ]),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => app(RecepcionHoyQuery::class)->todayAppointments())
            ->poll('30s')
            ->stackedOnMobile()
            ->searchPlaceholder(__('sigcm.reception_today.search'))
            ->defaultSort(fn (Builder $query): Builder => app(RecepcionHoyQuery::class)->orderByArrival($query, $this->getTableGrouping() !== null))
            ->persistFiltersInSession()
            ->groups([
                Group::make('doctor.last_names')
                    ->getKeyFromRecordUsing(fn (Appointment $record): int => $record->doctor_id)
                    ->label(__('sigcm.fields.doctor'))
                    ->getTitleFromRecordUsing(fn (Appointment $record): string => $record->doctor->full_name ?? '-')
                    ->collapsible(),
            ])
            ->defaultGroup('doctor.last_names')
            ->columns([
                TextColumn::make('starts_at')
                    ->label(__('sigcm.medico_dashboard.columns.time'))
                    ->dateTime('H:i', timezone: fn (): string => app(ClinicTimezone::class)->forCurrentSite()),
                TextColumn::make('patient.full_name')
                    ->label(__('sigcm.fields.patient'))
                    ->searchable(['first_names', 'last_names', 'document_number', 'phone'])
                    ->color('primary')
                    ->url(fn (Appointment $record): string => PatientResource::getUrl('view', ['record' => $record->patient_id]))
                    ->description(fn (Appointment $record): string => app(RecepcionHoyQuery::class)->patientMetaLine($record))
                    ->wrap(),
                TextColumn::make('active_allergies')
                    ->label(__('sigcm.patients.allergies_tab'))
                    ->badge()
                    ->color(fn (Appointment $record): string => app(RecepcionHoyQuery::class)->activeAllergyLabels($record) !== []
                        ? 'danger'
                        : 'gray')
                    ->state(fn (Appointment $record): array|string => app(RecepcionHoyQuery::class)->activeAllergyLabels($record)
                        ?: (string) __('sigcm.reception_today.no_allergies')),
                TextColumn::make('doctor.full_name')
                    ->label(__('sigcm.fields.doctor'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('status')
                    ->label(__('sigcm.fields.status'))
                    ->badge(),
                TextColumn::make('wait_minutes')
                    ->label(__('sigcm.medico_dashboard.columns.wait'))
                    ->state(function (Appointment $record): string {
                        $minutes = app(RecepcionHoyQuery::class)->waitMinutes($record);

                        return $minutes !== null
                            ? (string) __('sigcm.medico_dashboard.wait_minutes', ['minutes' => $minutes])
                            : '—';
                    })
                    ->badge()
                    ->color(fn (Appointment $record): string => $record->currentStatus() === AppointmentStatus::CheckedIn
                        ? 'primary'
                        : 'gray'),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('sigcm.fields.status'))
                    ->options(AppointmentStatus::class),
                SelectFilter::make('doctor_id')
                    ->label(__('sigcm.fields.doctor'))
                    ->relationship('doctor', 'last_names', modifyQueryUsing: fn (Builder $query): Builder => $query
                        ->whereIn('doctors.id', app(RecepcionHoyQuery::class)->todayAppointments()->select('doctor_id')))
                    ->getOptionLabelFromRecordUsing(fn (Doctor $record): string => $record->full_name)
                    ->searchable(['first_names', 'last_names'])
                    ->preload(),
            ])
            ->recordActions([
                Action::make('confirmar')
                    ->label(__('sigcm.actions.confirm'))
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('info')
                    ->visible(fn (Appointment $record): bool => $record->currentStatus() === AppointmentStatus::Pending
                        && (Auth::user()?->can('update', $record) ?? false))
                    ->authorize(fn (Appointment $record): bool => Auth::user()?->can('update', $record) ?? false)
                    ->action(function (Appointment $record): void {
                        self::runAction(
                            fn (): Appointment => app(ConfirmarCita::class)->handle($record, Auth::id()),
                            __('sigcm.schedule.transition_error'),
                            __('sigcm.schedule.confirmed_ok'),
                        );
                    }),
                Action::make('llegoEnSala')
                    ->label(__('sigcm.reception_today.actions.check_in'))
                    ->icon(Heroicon::OutlinedCheckBadge)
                    ->color('primary')
                    ->visible(fn (Appointment $record): bool => in_array($record->currentStatus(), [AppointmentStatus::Pending, AppointmentStatus::Confirmed], true)
                        && ! $record->isPastTolerance()
                        && (Auth::user()?->can('update', $record) ?? false))
                    ->authorize(fn (Appointment $record): bool => Auth::user()?->can('update', $record) ?? false)
                    ->action(function (Appointment $record): void {
                        self::runAction(
                            fn (): Appointment => app(RegistrarLlegada::class)->handle($record, Auth::id()),
                            __('sigcm.schedule.transition_error'),
                            __('sigcm.schedule.checked_in_ok'),
                        );
                    }),
                Action::make('noAsistio')
                    ->label(__('sigcm.actions.no_show'))
                    ->icon(Heroicon::OutlinedUserMinus)
                    ->color('gray')
                    ->requiresConfirmation()
                    ->visible(fn (Appointment $record): bool => in_array($record->currentStatus(), [AppointmentStatus::Pending, AppointmentStatus::Confirmed], true)
                        && (Auth::user()?->can('update', $record) ?? false))
                    ->authorize(fn (Appointment $record): bool => Auth::user()?->can('update', $record) ?? false)
                    ->action(function (Appointment $record): void {
                        self::runAction(
                            fn (): Appointment => app(MarcarNoAsistio::class)->handle($record, Auth::id()),
                            __('sigcm.schedule.transition_error'),
                            __('sigcm.schedule.no_show_ok'),
                        );
                    }),
                AppointmentResource::makeRescheduleAction(),
                AppointmentResource::makeCancelAction(),
                Action::make('corregirVencida')
                    ->label(__('sigcm.reception_today.actions.correct_expired'))
                    ->icon(Heroicon::OutlinedWrenchScrewdriver)
                    ->color('warning')
                    ->visible(fn (Appointment $record): bool => $record->isExpired()
                        && (Auth::user()?->can('update', $record) ?? false))
                    ->authorize(fn (Appointment $record): bool => Auth::user()?->can('update', $record) ?? false)
                    ->modalHeading(__('sigcm.schedule.form.correct_status_heading'))
                    ->modalDescription(__('sigcm.schedule.form.correct_status_desc'))
                    ->schema([
                        Select::make('status')
                            ->label(__('sigcm.fields.status'))
                            ->options(fn (Appointment $record): array => app(AppointmentStatusPolicy::class)->correctionOptions($record))
                            ->required(),
                        Textarea::make('reason')
                            ->label(__('sigcm.schedule.form.correct_status_reason'))
                            ->rows(2)
                            ->required()
                            ->maxLength(300),
                    ])
                    ->action(function (Appointment $record, array $data): void {
                        self::runAction(
                            fn (): Appointment => app(CorregirEstadoCita::class)->handle(
                                appointment: $record,
                                actorUserId: Auth::id(),
                                targetStatus: AppointmentStatus::from((string) $data['status']),
                                reason: (string) $data['reason'],
                            ),
                            __('sigcm.schedule.form.corrected_error'),
                            __('sigcm.schedule.form.corrected_ok'),
                        );
                    }),
                AppointmentResource::makeChargeAction(),
            ])
            ->toolbarActions([
                BulkAction::make('confirmarSeleccionadas')
                    ->label(__('sigcm.reception_today.actions.bulk_confirm'))
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('info')
                    ->requiresConfirmation()
                    ->deselectRecordsAfterCompletion()
                    ->action(function (Collection $records): void {
                        $confirmed = 0;

                        foreach ($records as $record) {
                            if (! $record instanceof Appointment || $record->currentStatus() !== AppointmentStatus::Pending) {
                                continue;
                            }

                            if (! (Auth::user()?->can('update', $record) ?? false)) {
                                continue;
                            }

                            try {
                                app(ConfirmarCita::class)->handle($record, Auth::id());
                                $confirmed++;
                            } catch (Throwable) {
                                // Se omiten filas cuya transición o regla de negocio impida confirmar.
                            }
                        }

                        Notification::make()
                            ->title(trans_choice('sigcm.reception_today.bulk_confirmed_ok', $confirmed, ['count' => $confirmed]))
                            ->status($confirmed > 0 ? 'success' : 'warning')
                            ->send();
                    }),
            ])
            ->emptyStateHeading(__('sigcm.reception_today.empty_heading'))
            ->emptyStateDescription(__('sigcm.reception_today.empty_description'))
            ->emptyStateActions([
                Action::make('nuevaCitaVacio')
                    ->label(__('sigcm.actions.new_appointment'))
                    ->icon(Heroicon::OutlinedPlus)
                    ->visible(fn (): bool => Auth::user()?->can('create', Appointment::class) ?? false)
                    ->url(fn (): string => AppointmentResource::getUrl('create')),
                Action::make('verAgendaVacio')
                    ->label(__('sigcm.reception_today.actions.go_agenda'))
                    ->icon(Heroicon::OutlinedCalendarDateRange)
                    ->color('gray')
                    ->visible(fn (): bool => Auth::user()?->can('viewAny', Appointment::class) ?? false)
                    ->url(fn (): string => AgendaMedicaPage::getUrl()),
            ]);
    }

    /**
     * @param  callable(): mixed  $callback
     */
    private static function runAction(callable $callback, string $errorTitle, string $successTitle): void
    {
        try {
            $callback();
            Notification::make()->title($successTitle)->success()->send();
        } catch (Throwable $exception) {
            Notification::make()
                ->title($errorTitle)
                ->body(app(PostgresErrorTranslator::class)->message($exception))
                ->danger()
                ->persistent()
                ->send();
        }
    }
}
