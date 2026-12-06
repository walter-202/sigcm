<?php

namespace App\Filament\Widgets;

use App\Actions\Appointments\CancelarCita;
use App\Actions\Appointments\ConfirmarCita;
use App\Actions\Appointments\MarcarNoAsistio;
use App\Actions\Appointments\RegistrarLlegada;
use App\Actions\Appointments\ReprogramarCita;
use App\Actions\Appointments\ReservarCita;
use App\Data\Appointments\ReprogramarCitaData;
use App\Data\Appointments\ReservarCitaData;
use App\Enums\AppointmentStatus;
use App\Filament\Resources\Appointments\AppointmentResource;
use App\Filament\Resources\Appointments\Schemas\AppointmentForm;
use App\Filament\Resources\MedicalConsultations\MedicalConsultationResource;
use App\Models\Appointment;
use App\Models\MedicalConsultation;
use App\Models\User;
use App\Policies\AppointmentPolicy;
use App\Support\Appointments\AppointmentSchedulePolicy;
use App\Support\Appointments\AppointmentScope;
use App\Support\Database\PostgresErrorTranslator;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Guava\Calendar\Enums\CalendarViewType;
use Guava\Calendar\Enums\Context;
use Guava\Calendar\Filament\CalendarWidget;
use Guava\Calendar\ValueObjects\CalendarEvent;
use Guava\Calendar\ValueObjects\DateClickInfo;
use Guava\Calendar\ValueObjects\EventDropInfo;
use Guava\Calendar\ValueObjects\EventResizeInfo;
use Guava\Calendar\ValueObjects\FetchInfo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Livewire\Attributes\On;
use Throwable;

class AgendaCalendarWidget extends CalendarWidget
{
    protected static bool $isDiscovered = false;

    protected static bool $isLazy = false;

    protected string $view = 'filament.widgets.agenda-calendar-widget';

    protected CalendarViewType $calendarView = CalendarViewType::TimeGridWeek;

    protected ?string $locale = 'es';

    // La agenda muestra y recibe horas en la zona de la app (America/La_Paz), sin depender del navegador.
    protected bool $useFilamentTimezone = true;

    protected bool $eventClickEnabled = true;

    protected bool $dateClickEnabled = true;

    protected bool $eventDragEnabled = true;

    protected bool $eventResizeEnabled = true;

    protected bool $dayMaxEvents = true;

    /**
     * Citas creadas en la petición actual, para no repetir el toast si la
     * acción se ejecuta dos veces por el mismo envío.
     *
     * @var array<int, int|string>
     */
    public array $createdInThisRequest = [];

    public ?int $doctorId = null;

    public ?string $statusFilter = null;

    /**
     * Un médico abre el calendario en su propia agenda (P1-D). Puede cambiarla
     * a otra para consultarla, pero todas las acciones quedan en solo lectura
     * por la Policy.
     */
    public function mount(): void
    {
        $user = Auth::user();

        if ($user !== null && $this->doctorId === null) {
            $this->doctorId = AppointmentPolicy::doctorIdFor($user);
        }
    }

    public function getHeading(): string
    {
        return __('sigcm.schedule.title');
    }

    /**
     * En pantallas angostas (< 640 px) la semana no cabe: el calendario abre en vista de día
     * y la barra apila sus controles (CSS de la vista). En escritorio se mantiene la semana.
     *
     * @return array<string, mixed>
     */
    public function getOptions(): array
    {
        return [
            'allDaySlot' => false,
            'slotMinTime' => '07:00:00',
            'slotMaxTime' => '20:00:00',
            'nowIndicator' => true,
            'headerToolbar' => [
                'start' => 'title',
                'center' => '',
                'end' => 'dayGridMonth,timeGridWeek,timeGridDay,listWeek today prev,next',
            ],
            'buttonText' => [
                'today' => __('calendario.toolbar.today'),
                'prev' => __('calendario.toolbar.prev'),
                'next' => __('calendario.toolbar.next'),
                'dayGridMonth' => __('calendario.views.month'),
                'timeGridWeek' => __('calendario.views.week'),
                'timeGridDay' => __('calendario.views.day'),
                'listWeek' => __('calendario.views.list'),
            ],
            'titleFormat' => [
                'year' => 'numeric',
                'month' => 'long',
                'day' => 'numeric',
            ],
            'dayHeaderFormat' => [
                'weekday' => 'short',
                'day' => 'numeric',
            ],
            'listDayFormat' => [
                'weekday' => 'long',
                'day' => 'numeric',
                'month' => 'long',
            ],
            'noEventsContent' => __('calendario.no_events'),
        ];
    }

    /**
     * Leyenda de estados con los mismos colores que usa cada evento del calendario.
     *
     * @return array<int, array{label: string, background: string, text: string}>
     */
    public function getStatusLegend(): array
    {
        $legend = [];

        foreach (AppointmentStatus::cases() as $status) {
            [$background, $text] = $this->resolveStatusColors($status);

            $legend[] = [
                'label' => $status->getLabel(),
                'background' => $background,
                'text' => $text,
            ];
        }

        return $legend;
    }

    #[On('agenda-filter-updated')]
    public function applyFilters(?int $doctorId = null, ?string $statusFilter = null): void
    {
        // Un médico no puede abrir el resto de la agenda ni desde el filtro: se
        // queda en su propio id aunque el payload traiga otro.
        $ownDoctorId = AppointmentPolicy::doctorIdFor(Auth::user() ?? new User);

        $this->doctorId = $ownDoctorId ?? ($doctorId ?: null);
        $this->statusFilter = $statusFilter ?: null;
        $this->refreshRecords();
    }

    /**
     * Guava filtra las acciones ocultas sin reindexar; con huecos Livewire serializa un objeto
     * en vez de un arreglo y el JS del calendario no dibuja el menú. `values()` deja 0..n-1.
     *
     * @param  array<string, mixed>  $data
     * @return Collection<int, string>
     */
    public function getContextMenuActionsUsing(Context $context, array $data = []): Collection
    {
        return parent::getContextMenuActionsUsing($context, $data)->values();
    }

    /**
     * @return Collection<int, CalendarEvent>
     */
    protected function getEvents(FetchInfo $info): Collection
    {
        // El médico ve solo su agenda: el filtro de la barra no puede abrirle
        // la de otro médico aunque lo intente por Livewire.
        return AppointmentScope::apply(Appointment::query())
            ->with(['patient', 'doctor', 'medicalConsultation'])
            ->when($this->doctorId !== null, fn (Builder $query): Builder => $query->where('doctor_id', $this->doctorId))
            ->when(filled($this->statusFilter), fn (Builder $query): Builder => $query->where('status', $this->statusFilter))
            ->where('starts_at', '<', $info->end)
            ->where('ends_at', '>', $info->start)
            ->orderBy('starts_at')
            ->get()
            ->map(function (Model $model): CalendarEvent {
                /** @var Appointment $appointment */
                $appointment = $model;
                [$bgColor, $textColor] = $this->resolveStatusColors($appointment->status);
                $isActive = in_array($appointment->status, [
                    AppointmentStatus::Pending,
                    AppointmentStatus::Confirmed,
                    AppointmentStatus::CheckedIn,
                ], true);

                $patientName = $appointment->patient?->full_name ?? "Paciente #{$appointment->patient_id}";
                $doctorLast = $appointment->doctor?->last_names ?? 'Médico';
                $statusLabel = $appointment->status->getLabel();

                return CalendarEvent::make($appointment)
                    ->title("{$patientName} · {$doctorLast} · {$statusLabel}")
                    ->start($appointment->starts_at)
                    ->end($appointment->ends_at)
                    ->backgroundColor($bgColor)
                    ->textColor($textColor)
                    ->editable($isActive);
            });
    }

    protected function onDateClick(DateClickInfo $info): void
    {
        if (! (Auth::user()?->can('create', Appointment::class) ?? false)) {
            return;
        }

        $start = $info->date->copy();
        if ($info->allDay) {
            $start = $start->setTime(9, 0);
        }

        $end = $start->copy()->addMinutes(AppointmentSchedulePolicy::for()->slotMinutes());

        try {
            $this->assertSchedulableSlot($start, $end);
        } catch (InvalidArgumentException $exception) {
            $this->notifyCreateError($exception->getMessage());

            return;
        }

        $this->mountAction('createAppointment', [
            'starts_at' => $start->format('Y-m-d H:i:s'),
            'ends_at' => $end->format('Y-m-d H:i:s'),
            'doctor_id' => $this->doctorId,
        ]);
    }

    protected function onEventDrop(EventDropInfo $info, Model $event): bool
    {
        if (! $event instanceof Appointment) {
            return false;
        }

        return $this->reprogramFromCalendar($event, $info->event->getStart(), $info->event->getEnd());
    }

    protected function onEventResize(EventResizeInfo $info, Model $event): bool
    {
        if (! $event instanceof Appointment) {
            return false;
        }

        return $this->reprogramFromCalendar($event, $info->event->getStart(), $info->event->getEnd());
    }

    public function createAppointmentAction(): Action
    {
        return Action::make('createAppointment')
            ->label(__('sigcm.actions.new_appointment'))
            ->modalHeading(__('sigcm.actions.new_appointment'))
            ->model(Appointment::class)
            ->authorize(fn (): bool => Auth::user()?->can('create', Appointment::class) ?? false)
            ->schema(fn (Schema $schema): Schema => AppointmentForm::configure($schema)->model(Appointment::class))
            ->fillForm(fn (array $arguments): array => [
                'doctor_id' => $arguments['doctor_id'] ?? $this->doctorId,
                'starts_at' => $arguments['starts_at'] ?? now()->addHour()->startOfHour()->format('Y-m-d H:i:s'),
                'ends_at' => $arguments['ends_at'] ?? now()->addHour()->startOfHour()->addMinutes(30)->format('Y-m-d H:i:s'),
                'status' => AppointmentStatus::Pending->value,
            ])
            ->action(function (array $data): void {
                // El calendario puede ejecutar la acción más de una vez para el
                // mismo envío (re-render del modal); el aviso se emite una sola
                // vez por cita creada.

                try {
                    // La sede que el modal pidió al usuario tiene que llegar a la
                    // acción: sin ella, un `super_admin` en «Todas» elegía Sede y
                    // aun así recibía `site_required`.
                    $appointment = app(ReservarCita::class)->handle(new ReservarCitaData(
                        patientId: (int) $data['patient_id'],
                        doctorId: (int) $data['doctor_id'],
                        startsAt: (string) $data['starts_at'],
                        endsAt: (string) $data['ends_at'],
                        createdByUserId: Auth::id(),
                        reason: filled($data['reason'] ?? null) ? (string) $data['reason'] : null,
                        status: AppointmentStatus::tryFrom((string) ($data['status'] ?? '')) ?? AppointmentStatus::Pending,
                        siteId: filled($data['site_id'] ?? null) ? (int) $data['site_id'] : null,
                        serviceId: filled($data['service_id'] ?? null) ? (int) $data['service_id'] : null,
                    ));

                    if (! in_array($appointment->getKey(), $this->createdInThisRequest, true)) {
                        $this->createdInThisRequest[] = $appointment->getKey();

                        Notification::make()
                            ->title(__('sigcm.schedule.created_ok'))
                            ->success()
                            ->send();
                    }

                    $this->refreshRecords();
                } catch (Throwable $exception) {
                    $this->notifyCreateError(app(PostgresErrorTranslator::class)->message($exception));
                }
            });
    }

    /**
     * @return array<Action>
     */
    public function getEventClickContextMenuActions(): array
    {
        return [
            Action::make('atenderCita')
                ->label(__('sigcm.actions.attend'))
                ->icon(Heroicon::OutlinedClipboardDocumentCheck)
                ->color('success')
                ->record(fn (): ?Model => $this->getEventRecord())
                ->authorize(fn (Appointment $record): bool => (bool) Auth::user()?->can('update', $record))
                ->visible(fn (Appointment $record): bool => $record->medicalConsultation === null
                    && in_array($record->status, [
                        AppointmentStatus::Pending,
                        AppointmentStatus::Confirmed,
                        AppointmentStatus::CheckedIn,
                    ], true)
                    && (bool) Auth::user()?->can('update', $record)
                    && Auth::user()->can('create', MedicalConsultation::class))
                ->url(fn (Appointment $record): string => MedicalConsultationResource::getUrl('create', [
                    'appointment_id' => $record->id,
                ])),

            Action::make('confirmarCita')
                ->label(__('sigcm.actions.confirm'))
                ->icon(Heroicon::OutlinedCheckCircle)
                ->color('info')
                ->record(fn (): ?Model => $this->getEventRecord())
                ->authorize(fn (Appointment $record): bool => Auth::user()?->can('update', $record) ?? false)
                ->visible(fn (?Appointment $record): bool => $record?->status === AppointmentStatus::Pending)
                ->action(function (Appointment $record): void {
                    $this->runAppointmentTransition(
                        $record,
                        fn (Appointment $appointment): Appointment => app(ConfirmarCita::class)->handle($appointment, Auth::id()),
                        __('sigcm.schedule.confirmed_ok'),
                    );
                }),

            Action::make('registrarLlegada')
                ->label(__('sigcm.actions.check_in'))
                ->icon(Heroicon::OutlinedCheckBadge)
                ->color('primary')
                ->record(fn (): ?Model => $this->getEventRecord())
                ->authorize(fn (Appointment $record): bool => Auth::user()?->can('update', $record) ?? false)
                ->visible(fn (?Appointment $record): bool => $record !== null && in_array($record->status, [
                    AppointmentStatus::Pending,
                    AppointmentStatus::Confirmed,
                ], true))
                ->action(function (Appointment $record): void {
                    $this->runAppointmentTransition(
                        $record,
                        fn (Appointment $appointment): Appointment => app(RegistrarLlegada::class)->handle($appointment, Auth::id()),
                        __('sigcm.schedule.checked_in_ok'),
                    );
                }),

            Action::make('reprogramarCita')
                ->label(__('sigcm.actions.reschedule'))
                ->icon(Heroicon::OutlinedCalendarDays)
                ->color('warning')
                ->record(fn (): ?Model => $this->getEventRecord())
                ->authorize(fn (Appointment $record): bool => Auth::user()?->can('update', $record) ?? false)
                ->visible(fn (?Appointment $record): bool => $record !== null && in_array($record->status, [
                    AppointmentStatus::Pending,
                    AppointmentStatus::Confirmed,
                    AppointmentStatus::CheckedIn,
                ], true))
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
                        ->maxLength(255),
                ])
                ->fillForm(fn (Appointment $record): array => [
                    'new_start' => $record->starts_at,
                    'new_end' => $record->ends_at,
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
                        Notification::make()->title(__('sigcm.schedule.rescheduled_ok'))->success()->send();
                        $this->refreshRecords();
                    } catch (Throwable $exception) {
                        Notification::make()
                            ->title(__('sigcm.schedule.reschedule_error'))
                            ->body(app(PostgresErrorTranslator::class)->message($exception))
                            ->danger()
                            ->persistent()
                            ->send();
                    }
                }),

            Action::make('marcarNoAsistio')
                ->label(__('sigcm.actions.no_show'))
                ->icon(Heroicon::OutlinedUserMinus)
                ->color('gray')
                ->record(fn (): ?Model => $this->getEventRecord())
                ->requiresConfirmation()
                ->authorize(fn (Appointment $record): bool => Auth::user()?->can('update', $record) ?? false)
                ->visible(fn (?Appointment $record): bool => $record !== null && in_array($record->status, [
                    AppointmentStatus::Pending,
                    AppointmentStatus::Confirmed,
                ], true))
                ->action(function (Appointment $record): void {
                    $this->runAppointmentTransition(
                        $record,
                        fn (Appointment $appointment): Appointment => app(MarcarNoAsistio::class)->handle($appointment, Auth::id()),
                        __('sigcm.schedule.no_show_ok'),
                    );
                }),

            Action::make('cancelarCita')
                ->label(__('sigcm.actions.cancel'))
                ->icon(Heroicon::OutlinedXCircle)
                ->color('danger')
                ->record(fn (): ?Model => $this->getEventRecord())
                ->authorize(fn (Appointment $record): bool => Auth::user()?->can('update', $record) ?? false)
                ->visible(fn (?Appointment $record): bool => $record !== null && in_array($record->currentStatus(), [
                    AppointmentStatus::Pending,
                    AppointmentStatus::Confirmed,
                    AppointmentStatus::CheckedIn,
                ], true))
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

                        Notification::make()->title(__('sigcm.schedule.cancelled_ok'))->success()->send();
                        $this->refreshRecords();
                    } catch (Throwable $exception) {
                        Notification::make()
                            ->title(__('sigcm.schedule.cancel_error'))
                            ->body(app(PostgresErrorTranslator::class)->message($exception))
                            ->danger()
                            ->persistent()
                            ->send();
                    }
                }),

            Action::make('verDetalleCita')
                ->label(__('sigcm.actions.view_detail'))
                ->icon(Heroicon::OutlinedEye)
                ->record(fn (): ?Model => $this->getEventRecord())
                ->authorize(fn (Appointment $record): bool => Auth::user()?->can('view', $record) ?? false)
                ->url(fn (Appointment $record): string => AppointmentResource::getUrl('view', ['record' => $record])),
        ];
    }

    /**
     * Reprograma desde arrastrar o redimensionar con las mismas reglas del formulario:
     * futuro, horario de atención, solape del paciente y registro del motivo en el historial.
     *
     * Arrastrar y redimensionar no pueden cambiar el estado de la cita: la policy
     * (`update`) y `reprogramarCitaSegura` rechazan las que ya están cerradas.
     */
    private function reprogramFromCalendar(
        Appointment $appointment,
        CarbonInterface|string $newStart,
        CarbonInterface|string $newEnd,
    ): bool {
        if (! (Auth::user()?->can('update', $appointment) ?? false)) {
            Notification::make()
                ->title(__('sigcm.schedule.errors.permission_denied'))
                ->body(__('sigcm.schedule.errors.permission_denied_body'))
                ->danger()
                ->send();

            return false;
        }

        try {
            app(ReprogramarCita::class)->handle(
                appointment: $appointment,
                actorUserId: Auth::id(),
                data: new ReprogramarCitaData(
                    newStart: $newStart,
                    newEnd: $newEnd,
                    reason: __('sigcm.schedule.reschedule_drag_reason'),
                ),
            );
        } catch (Throwable $exception) {
            Notification::make()
                ->title(__('sigcm.schedule.reschedule_error'))
                ->body(app(PostgresErrorTranslator::class)->message($exception))
                ->danger()
                ->persistent()
                ->send();

            return false;
        }

        Notification::make()
            ->title(__('sigcm.schedule.rescheduled_ok'))
            ->success()
            ->send();

        $this->refreshRecords();

        return true;
    }

    /**
     * Reglas que el calendario debe aplicar antes de abrir el formulario modal:
     * un clic en la grilla no pasa por la validación del formulario, así que el
     * bloque se rechaza aquí con notificación en español.
     */
    private function assertSchedulableSlot(
        CarbonInterface|string $start,
        CarbonInterface|string $end,
    ): void {
        $policy = AppointmentSchedulePolicy::for();

        $policy->assertStartIsSchedulable($start);
        $policy->assertEndsAfterStart($start, $end);
        $policy->assertEndIsSchedulable($end);
    }

    private function notifyCreateError(string $message): void
    {
        Notification::make()
            ->title(__('sigcm.schedule.create_error'))
            ->body($message)
            ->danger()
            ->persistent()
            ->send();
    }

    /**
     * Ejecuta una transición del flujo y notifica en español.
     *
     * @param  callable(Appointment): Appointment  $callback
     */
    private function runAppointmentTransition(Appointment $appointment, callable $callback, string $successTitle): void
    {
        try {
            $callback($appointment);
            Notification::make()->title($successTitle)->success()->send();
            $this->refreshRecords();
        } catch (Throwable $exception) {
            Notification::make()
                ->title(__('sigcm.schedule.transition_error'))
                ->body(app(PostgresErrorTranslator::class)->message($exception))
                ->danger()
                ->send();
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveStatusColors(?AppointmentStatus $status): array
    {
        return match ($status) {
            AppointmentStatus::Pending => ['#FEF3C7', '#92400E'],
            AppointmentStatus::Confirmed => ['#DBEAFE', '#1E40AF'],
            AppointmentStatus::CheckedIn => ['#CCFBF1', '#115E59'],
            AppointmentStatus::Completed => ['#DCFCE7', '#166534'],
            AppointmentStatus::Cancelled => ['#FEE2E2', '#991B1B'],
            AppointmentStatus::NoShow => ['#E2E8F0', '#334155'],
            AppointmentStatus::Expired => ['#EDE9FE', '#5B21B6'],
            default => ['#E2E8F0', '#1E293B'],
        };
    }
}
