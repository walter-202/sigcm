<?php

namespace App\Filament\Resources\Appointments\Schemas;

use App\Actions\Patients\CrearPacienteRapido;
use App\Enums\AppointmentStatus;
use App\Filament\Resources\Patients\Schemas\PatientDuplicateCallouts;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Queries\PacienteDuplicadoQuery;
use App\Queries\ServicioAgendaQuery;
use App\Support\Appointments\AppointmentSchedulePolicy;
use App\Support\Appointments\AppointmentStatusPolicy;
use App\Support\Appointments\DoctorSiteAssignment;
use App\Support\Sites\CurrentSite;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;

class AppointmentForm
{
    /**
     * ¿Hay que pedir la sede explícitamente al crear?
     *
     * Sí cuando no hay sede elegida y el usuario puede operar en varias
     * (incluido `super_admin` en modo «Todas»): crear en la primera sede por id
     * escondía la sede, el precio y la caja equivocados. Solo se calla cuando la
     * sede es única e inequívoca.
     */
    private static function needsExplicitSite(): bool
    {
        $user = auth()->user();

        if ($user === null) {
            return false;
        }

        $currentSite = app(CurrentSite::class);

        return $currentSite->id() === null
            && $currentSite->availableFor($user)->count() > 1;
    }

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('sigcm.schedule.form.section'))
                    ->description(__('sigcm.schedule.form.section_desc'))
                    ->columns(2)
                    ->columnSpanFull()
                    ->schema([
                        Select::make('patient_id')
                            ->label(__('sigcm.fields.patient'))
                            ->placeholder(__('sigcm.patients.quick_create.search_placeholder'))
                            ->relationship(
                                name: 'patient',
                                titleAttribute: 'first_names',
                                modifyQueryUsing: fn (Builder $query): Builder => $query
                                    ->where('is_active', true)
                                    ->orderBy('last_names'),
                            )
                            ->getOptionLabelFromRecordUsing(fn (Patient $record): string => app(PacienteDuplicadoQuery::class)->formatOptionLabel($record))
                            ->searchable(['first_names', 'last_names', 'document_number', 'phone'])
                            ->preload()
                            ->createOptionAction(fn (Action $action): Action => $action
                                ->modalHeading(__('sigcm.patients.quick_create.heading'))
                                ->modalDescription(__('sigcm.patients.quick_create.description'))
                                ->modalSubmitActionLabel(__('sigcm.patients.quick_create.submit'))
                                ->modalWidth('2xl')
                                ->visible(fn (): bool => auth()->user()?->can('create', Patient::class) ?? false))
                            ->createOptionForm(PatientDuplicateCallouts::quickCreateSchema())
                            ->createOptionUsing(fn (array $data): int => (int) app(CrearPacienteRapido::class)->handle($data)->getKey())
                            ->default(fn (): ?int => request()->integer('patient_id') ?: null)
                            ->live()
                            ->required(),
                        Select::make('site_id')
                            ->label(__('caja.fields.site'))
                            ->options(fn (): array => app(CurrentSite::class)
                                ->availableFor(auth()->user())
                                ->pluck('name', 'id')
                                ->all())
                            ->default(fn (): ?int => app(CurrentSite::class)->resolveId())
                            // Con varias sedes y ninguna elegida hay que decidir
                            // dónde se crea la cita (y su cobro). Solo se pide
                            // cuando la sede no es inequívoca; si lo es, el
                            // campo ni se muestra.
                            ->required(fn (): bool => self::needsExplicitSite())
                            ->visible(fn (): bool => self::needsExplicitSite())
                            ->live()
                            ->afterStateUpdated(function (mixed $state, Get $get, callable $set): void {
                                $doctorId = $get('doctor_id');
                                if ($doctorId && ! DoctorSiteAssignment::options(Doctor::query(), (int) $state)
                                    ->whereKey($doctorId)->exists()) {
                                    $set('doctor_id', null);
                                }
                            })
                            ->disabled(fn (mixed $record): bool => self::isExisting($record)),
                        Select::make('doctor_id')
                            ->label(__('sigcm.fields.doctor'))
                            ->relationship(
                                name: 'doctor',
                                titleAttribute: 'first_names',
                                modifyQueryUsing: function (Builder $query, Get $get, mixed $record): Builder {
                                    $siteId = $record instanceof Appointment ? $record->site_id
                                        : ($get('site_id') ?: app(CurrentSite::class)->resolveId());

                                    return DoctorSiteAssignment::options($query, $siteId ? (int) $siteId : null)
                                        ->orderBy('last_names');
                                },
                            )
                            ->getOptionLabelFromRecordUsing(fn (Doctor $record): string => "{$record->full_name} ({$record->professional_license})")
                            ->searchable(['first_names', 'last_names', 'professional_license', 'specialty'])
                            ->preload()
                            ->live()
                            ->required(),
                        Select::make('service_id')
                            ->label(__('servicios.fields.service'))
                            ->relationship(
                                name: 'service',
                                titleAttribute: 'name',
                                modifyQueryUsing: fn (Builder $query): Builder => $query
                                    ->where('is_active', true)
                                    ->orderBy('name'),
                            )
                            ->searchable(['name', 'specialty'])
                            ->preload()
                            ->live()
                            // Opcional: las citas históricas o de agenda rápida
                            // no siempre tienen servicio; sin él no hay cobro.
                            ->afterStateUpdated(function (mixed $state, Get $get, callable $set): void {
                                $suggested = app(ServicioAgendaQuery::class)->suggestedEnd($state, $get('starts_at'));

                                if ($suggested !== null) {
                                    $set('ends_at', $suggested);
                                }
                            })
                            // P0-C (opción B): el servicio sí se puede agregar o
                            // cambiar al editar; el horario y el estado no. Al
                            // guardar, el cobro se crea o recalcula.
                            ->helperText(fn (mixed $record, Get $get): ?string => self::isExisting($record)
                                ? __('servicios.messages.service_change_syncs_charge')
                                : app(ServicioAgendaQuery::class)->priceHint($get('service_id'), $get('site_id'))),
                        DateTimePicker::make('starts_at')
                            ->label(__('sigcm.fields.starts_at'))
                            ->seconds(false)
                            ->minutesStep(fn (): int => AppointmentSchedulePolicy::for()->slotMinutes())
                            ->minDate(fn (mixed $record): mixed => self::isExisting($record)
                                ? null
                                : self::createPolicy()->minStartDate())
                            ->validationMessages([
                                'after_or_equal' => __('sigcm.schedule.form.starts_at_after_or_equal', [
                                    'date' => self::formattedMinimumStart(),
                                ]),
                            ])
                            ->helperText(fn (mixed $record): string => self::isExisting($record)
                                ? __('sigcm.schedule.form.schedule_readonly')
                                : self::scheduleHelperText())
                            ->rule(fn (Get $get, mixed $record): Closure => self::onlyOnCreateRule(
                                $record,
                                self::createPolicy()->startValidationRule(
                                    endResolver: fn (): mixed => $get('ends_at'),
                                    patientResolver: fn (): mixed => $get('patient_id'),
                                ),
                            ))
                            ->disabled(fn (mixed $record): bool => self::isExisting($record))
                            ->required(),
                        DateTimePicker::make('ends_at')
                            ->label(__('sigcm.fields.ends_at'))
                            ->seconds(false)
                            ->minutesStep(fn (): int => AppointmentSchedulePolicy::for()->slotMinutes())
                            ->after('starts_at')
                            ->rule(fn (mixed $record): Closure => self::onlyOnCreateRule(
                                $record,
                                AppointmentSchedulePolicy::for()->endValidationRule(),
                            ))
                            ->disabled(fn (mixed $record): bool => self::isExisting($record))
                            ->required(),
                        Select::make('status')
                            ->label(__('sigcm.fields.status'))
                            ->options(fn (mixed $record): array => self::statusOptions($record))
                            ->default(AppointmentStatus::Pending->value)
                            ->disabled(fn (mixed $record): bool => self::isExisting($record))
                            ->dehydrated(fn (mixed $record): bool => ! self::isExisting($record))
                            ->rule(fn (mixed $record): Closure => self::onlyOnCreateRule(
                                $record,
                                static function (string $attribute, mixed $value, Closure $fail): void {
                                    $allowed = array_keys(AppointmentStatusPolicy::creatableOptions());

                                    if (! in_array((string) $value, $allowed, true)) {
                                        $fail(__('validation.in', ['attribute' => __('sigcm.fields.status')]));
                                    }
                                },
                            ))
                            ->validationAttribute(__('sigcm.fields.status'))
                            ->helperText(fn (mixed $record): string => self::isExisting($record)
                                ? __('sigcm.schedule.form.status_readonly')
                                : __('sigcm.schedule.form.create_status_helper'))
                            ->required(),
                        Select::make('created_by_user_id')
                            ->label(__('sigcm.fields.created_by'))
                            ->relationship('createdByUser', 'name')
                            ->disabled()
                            ->dehydrated(false)
                            ->visibleOn('edit'),
                        Textarea::make('reason')
                            ->label(__('sigcm.fields.appointment_reason'))
                            ->rows(2)
                            ->columnSpanFull(),
                        Textarea::make('cancellation_reason')
                            ->label(__('sigcm.fields.cancellation_reason'))
                            ->rows(2)
                            ->visible(fn (mixed $record): bool => $record instanceof Appointment
                                && $record->currentStatus() === AppointmentStatus::Cancelled)
                            ->disabled()
                            ->dehydrated(false)
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    public static function createPolicy(): AppointmentSchedulePolicy
    {
        return AppointmentSchedulePolicy::for();
    }

    /**
     * Estados ofrecidos al crear: solo los que no nacen atendidos ni cerrados. Al
     * editar el campo queda deshabilitado con todos los estados como opciones para
     * que el estado actual siga siendo válido; el guardado descarta el valor.
     *
     * @return array<string, string>
     */
    public static function statusOptions(mixed $record): array
    {
        if (self::isExisting($record)) {
            return collect(AppointmentStatus::cases())
                ->mapWithKeys(static fn (AppointmentStatus $status): array => [$status->value => $status->getLabel()])
                ->all();
        }

        return AppointmentStatusPolicy::creatableOptions();
    }

    private static function onlyOnCreateRule(mixed $record, Closure $rule): Closure
    {
        return self::isExisting($record)
            ? static function (string $attribute, mixed $value, Closure $fail): void {}
        : $rule;
    }

    private static function isExisting(mixed $record): bool
    {
        return $record instanceof Appointment;
    }

    private static function scheduleHelperText(): string
    {
        $policy = self::createPolicy();

        return $policy->allowsPastScheduling()
            ? $policy->businessHoursSummary()
            : __('sigcm.schedule.form.business_hours_helper', [
                'summary' => $policy->businessHoursSummary(),
            ]).' '.__('sigcm.schedule.form.past_helper');
    }

    /**
     * Fecha mínima legible en el mensaje de validación (d/m/Y H:i en La Paz),
     * en lugar del ISO crudo que arma la regla `after_or_equal`.
     */
    private static function formattedMinimumStart(): string
    {
        return self::createPolicy()->now()->format('d/m/Y H:i');
    }
}
