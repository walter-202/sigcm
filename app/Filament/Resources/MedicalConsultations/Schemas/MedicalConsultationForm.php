<?php

declare(strict_types=1);

namespace App\Filament\Resources\MedicalConsultations\Schemas;

use App\Data\Clinical\VitalSignAssessment;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\MedicalConsultation;
use App\Models\Patient;
use App\Queries\PacienteDuplicadoQuery;
use App\Queries\PacienteResumenQuery;
use App\Support\Appointments\AppointmentScope;
use App\Support\Clinical\VitalSignEvaluator;
use App\Support\Sites\ClinicTimezone;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;

class MedicalConsultationForm
{
    public static function configure(Schema $schema): Schema
    {
        $evaluator = app(VitalSignEvaluator::class);
        $currentDoctorId = self::currentDoctorId();
        $prefillAppointmentId = request()->integer('appointment_id') ?: null;
        $prefillAppointment = $prefillAppointmentId ? Appointment::query()->find($prefillAppointmentId) : null;
        $prefillPatientId = request()->integer('patient_id') ?: $prefillAppointment?->patient_id;
        $prefillDoctorId = $currentDoctorId ?? $prefillAppointment?->doctor_id;
        $prefillChiefComplaint = filled($prefillAppointment?->reason) ? (string) $prefillAppointment->reason : null;

        $sections = self::buildSections(
            evaluator: $evaluator,
            prefillAppointmentId: $prefillAppointmentId,
            prefillPatientId: $prefillPatientId,
            prefillDoctorId: $prefillDoctorId,
            prefillChiefComplaint: $prefillChiefComplaint,
        );

        $mainFlow = $schema->getOperation() === 'edit'
            ? Tabs::make('consultaTabs')
                ->persistTabInQueryString('paso')
                ->tabs(array_map(
                    static fn (array $section): Tab => Tab::make($section['label'])
                        ->icon($section['icon'])
                        ->schema($section['components']),
                    $sections,
                ))
            : Wizard::make(array_map(
                static fn (array $section): Step => Step::make($section['label'])
                    ->description($section['description'])
                    ->icon($section['icon'])
                    ->schema($section['components']),
                $sections,
            ))
                ->skippable(false)
                ->nextAction(fn (Action $action): Action => $action->label(__('sigcm.consultation.wizard.next_step')))
                ->previousAction(fn (Action $action): Action => $action->label(__('sigcm.consultation.wizard.prev_step')))
                ->submitAction(new HtmlString(''));

        return $schema
            ->components([
                Grid::make(12)
                    ->columnSpanFull()
                    ->schema([
                        Group::make([$mainFlow])
                            ->columnSpan(['default' => 12, 'lg' => 8]),
                        PatientClinicalContext::make(),
                    ]),
            ]);
    }

    /**
     * Perfil médico de la cuenta conectada. Si existe, el formulario fija y
     * bloquea `doctor_id` a ese perfil para que un médico no registre consultas
     * a nombre de otro.
     */
    public static function currentDoctorId(): ?int
    {
        $user = Auth::user();

        return $user?->doctor?->getKey();
    }

    /**
     * @return list<array{label: string, description: string, icon: Heroicon, components: list<Component>}>
     */
    private static function buildSections(
        VitalSignEvaluator $evaluator,
        ?int $prefillAppointmentId,
        ?int $prefillPatientId,
        ?int $prefillDoctorId,
        ?string $prefillChiefComplaint,
    ): array {
        return [
            [
                'label' => (string) __('sigcm.consultation.wizard.steps.context'),
                'description' => (string) __('sigcm.consultation.wizard.steps.context_desc'),
                'icon' => Heroicon::OutlinedCalendarDays,
                'components' => self::contextStepComponents($prefillAppointmentId, $prefillPatientId, $prefillDoctorId),
            ],
            [
                'label' => (string) __('sigcm.consultation.wizard.steps.anamnesis'),
                'description' => (string) __('sigcm.consultation.wizard.steps.anamnesis_desc'),
                'icon' => Heroicon::OutlinedChatBubbleBottomCenterText,
                'components' => self::anamnesisStepComponents($prefillChiefComplaint),
            ],
            [
                'label' => (string) __('sigcm.consultation.wizard.steps.exam_vitals'),
                'description' => (string) __('sigcm.consultation.wizard.steps.exam_vitals_desc'),
                'icon' => Heroicon::OutlinedHeart,
                'components' => self::examAndVitalsStepComponents($evaluator),
            ],
            [
                'label' => (string) __('sigcm.consultation.wizard.steps.diagnosis_plan'),
                'description' => (string) __('sigcm.consultation.wizard.steps.diagnosis_plan_desc'),
                'icon' => Heroicon::OutlinedClipboardDocumentList,
                'components' => self::diagnosisAndPlanStepComponents(),
            ],
        ];
    }

    /**
     * @return list<Component>
     */
    private static function contextStepComponents(
        ?int $prefillAppointmentId,
        ?int $prefillPatientId,
        ?int $prefillDoctorId,
    ): array {
        return [
            Section::make(__('sigcm.consultation.sections.context'))
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    Select::make('appointment_id')
                        ->label(__('sigcm.fields.optional_appointment'))
                        ->relationship(
                            name: 'appointment',
                            titleAttribute: 'id',
                            modifyQueryUsing: fn (Builder $query, ?MedicalConsultation $record): Builder => AppointmentScope::apply($query)
                                ->with(['patient', 'doctor'])
                                ->where(function (Builder $sub) use ($record): void {
                                    $sub->whereDoesntHave('medicalConsultation');
                                    if ($record?->appointment_id !== null) {
                                        $sub->orWhere('id', $record->appointment_id);
                                    }
                                })
                                ->whereNotIn('status', [
                                    AppointmentStatus::Cancelled->value,
                                    AppointmentStatus::NoShow->value,
                                ]),
                        )
                        ->getOptionLabelFromRecordUsing(function (Appointment $record): string {
                            $tz = app(ClinicTimezone::class)->forCurrentSite();
                            $date = $record->starts_at->setTimezone($tz)->format('d/m/Y H:i');

                            return "CITA-#{$record->id} · {$record->patient?->full_name} ({$date})";
                        })
                        ->searchable()
                        ->preload()
                        ->default($prefillAppointmentId)
                        ->live()
                        ->afterStateUpdated(function (mixed $state, Get $get, Set $set): void {
                            if (blank($state)) {
                                return;
                            }

                            $appointment = Appointment::query()->find($state);

                            if (! $appointment instanceof Appointment) {
                                return;
                            }

                            $set('patient_id', $appointment->patient_id);

                            if (self::currentDoctorId() === null) {
                                $set('doctor_id', $appointment->doctor_id);
                            }

                            $localNow = app(ClinicTimezone::class)->now();
                            $appointmentMoment = $appointment->starts_at->setTimezone($localNow->getTimezone());
                            $targetMoment = $appointmentMoment->lessThanOrEqualTo($localNow)
                                ? $appointmentMoment
                                : $localNow;
                            $set('occurred_at', $targetMoment->format('Y-m-d H:i:s'));

                            if (blank($get('chief_complaint')) && filled($appointment->reason)) {
                                $set('chief_complaint', (string) $appointment->reason);
                            }
                        })
                        ->nullable(),
                    DateTimePicker::make('occurred_at')
                        ->label(__('sigcm.fields.occurred_at'))
                        ->default(fn () => app(ClinicTimezone::class)->now())
                        ->maxDate(fn () => app(ClinicTimezone::class)->now())
                        ->seconds(false)
                        ->required(),
                    Select::make('patient_id')
                        ->label(__('sigcm.fields.patient'))
                        ->relationship('patient', 'first_names')
                        ->getOptionLabelFromRecordUsing(fn (Patient $record): string => app(PacienteDuplicadoQuery::class)->formatOptionLabel($record))
                        ->searchable(['first_names', 'last_names', 'document_number', 'phone'])
                        ->preload()
                        ->default($prefillPatientId)
                        ->live()
                        ->required(),
                    Select::make('doctor_id')
                        ->label(__('sigcm.fields.attending_doctor'))
                        ->relationship('doctor', 'first_names')
                        ->getOptionLabelFromRecordUsing(fn (Doctor $record): string => "{$record->full_name} ({$record->professional_license})")
                        ->searchable(['first_names', 'last_names', 'professional_license'])
                        ->preload()
                        ->default($prefillDoctorId)
                        ->disabled(fn (): bool => self::currentDoctorId() !== null)
                        ->dehydrated()
                        ->required(),
                ]),
        ];
    }

    /**
     * @return list<Component>
     */
    private static function anamnesisStepComponents(?string $prefillChiefComplaint): array
    {
        return [
            Section::make(__('sigcm.consultation.sections.clinical_note'))
                ->schema([
                    Textarea::make('chief_complaint')
                        ->label(__('sigcm.consultation.sections.anamnesis_label'))
                        ->default($prefillChiefComplaint)
                        ->rows(3)
                        ->required()
                        ->columnSpanFull(),
                    Textarea::make('subjective')
                        ->label(__('sigcm.consultation.sections.subjective_label'))
                        ->rows(4)
                        ->columnSpanFull(),
                ]),
        ];
    }

    /**
     * @return list<Component>
     */
    private static function examAndVitalsStepComponents(VitalSignEvaluator $evaluator): array
    {
        return [
            Section::make(__('sigcm.consultation.sections.physical_exam_label'))
                ->schema([
                    Textarea::make('objective')
                        ->hiddenLabel()
                        ->rows(4)
                        ->columnSpanFull(),
                ]),

            Section::make(__('sigcm.consultation.sections.vitals'))
                ->schema([
                    Callout::make(__('sigcm.consultation.vitals.alerts.out_of_normal_heading'))
                        ->warning()
                        ->icon(Heroicon::OutlinedExclamationTriangle)
                        ->visible(fn (Get $get): bool => self::abnormalMessages($evaluator, $get('observations')) !== [])
                        ->description(fn (Get $get): string => (string) __('sigcm.consultation.vitals.alerts.out_of_normal_body', [
                            'items' => implode(' · ', self::abnormalMessages($evaluator, $get('observations'))),
                        ])),

                    Callout::make(function (Get $get) use ($evaluator): string {
                        $bmi = $evaluator->computeBmiFromRows(is_array($get('observations')) ? $get('observations') : []);

                        if ($bmi === null) {
                            return '';
                        }

                        $assessment = $evaluator->evaluate('bmi', $bmi);

                        return (string) __('sigcm.consultation.vitals.alerts.bmi_heading', [
                            'bmi' => $evaluator->formatNumber($bmi),
                            'status' => $assessment->badgeText,
                        ]);
                    })
                        ->status(function (Get $get) use ($evaluator): string {
                            $bmi = $evaluator->computeBmiFromRows(is_array($get('observations')) ? $get('observations') : []);

                            return ($bmi !== null && $evaluator->evaluate('bmi', $bmi)->isAbnormal())
                                ? 'warning'
                                : 'info';
                        })
                        ->icon(Heroicon::OutlinedCalculator)
                        ->visible(fn (Get $get): bool => $evaluator->computeBmiFromRows(is_array($get('observations')) ? $get('observations') : []) !== null)
                        ->description(fn (): string => (string) __('sigcm.consultation.vitals.alerts.bmi_body', [
                            'range' => '18.5-24.9 kg/m²',
                        ])),

                    Repeater::make('observations')
                        ->label(__('sigcm.fields.vitals_entries'))
                        ->relationship(
                            name: 'observations',
                            modifyQueryUsing: fn (Builder $query): Builder => $query->where('code', '!=', 'bmi'),
                        )
                        ->defaultItems(0)
                        ->addActionLabel(__('sigcm.consultation.vitals.add_action'))
                        ->table([
                            TableColumn::make(__('sigcm.fields.parameter'))->markAsRequired(),
                            TableColumn::make(__('sigcm.fields.value'))->markAsRequired(),
                            TableColumn::make(__('sigcm.fields.unit'))->width('95px'),
                            TableColumn::make(__('sigcm.fields.status'))->width('135px'),
                        ])
                        ->schema([
                            Hidden::make('value_text'),
                            Hidden::make('observed_at')
                                ->default(fn (): string => now()->toDateTimeString()),
                            Select::make('code')
                                ->hiddenLabel()
                                ->options(fn (): array => $evaluator->selectableOptions())
                                ->native(false)
                                ->live()
                                ->afterStateUpdated(function (?string $state, Set $set) use ($evaluator): void {
                                    $set('unit_code', $evaluator->unitFor($state));
                                    $set('systolic', null);
                                    $set('diastolic', null);

                                    if ($evaluator->isNumeric($state)) {
                                        $set('value_text', null);
                                    } else {
                                        $set('value_number', null);
                                    }
                                })
                                ->required(),
                            Group::make([
                                Grid::make(2)
                                    ->visible(fn (Get $get): bool => $get('code') === 'blood_pressure')
                                    ->schema([
                                        TextInput::make('systolic')
                                            ->hiddenLabel()
                                            ->placeholder(__('sigcm.consultation.vitals.bp_placeholder_sys'))
                                            ->prefix(__('sigcm.consultation.vitals.systolic'))
                                            ->numeric()
                                            ->minValue(50)
                                            ->maxValue(260)
                                            ->live(onBlur: true)
                                            ->dehydrated(false)
                                            ->afterStateHydrated(function (TextInput $component, Get $get) use ($evaluator): void {
                                                $parsed = $evaluator->parseBloodPressure(is_string($get('value_text')) ? $get('value_text') : null);
                                                if ($parsed !== null) {
                                                    $component->state($evaluator->formatNumber($parsed['systolic']));
                                                }
                                            })
                                            ->afterStateUpdated(fn (Get $get, Set $set) => self::syncBloodPressureText($evaluator, $get, $set))
                                            ->required(fn (Get $get): bool => $get('code') === 'blood_pressure' && blank($get('value_text')))
                                            ->rule(fn (Get $get): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($evaluator, $get): void {
                                                if ($get('code') !== 'blood_pressure') {
                                                    return;
                                                }

                                                $error = $evaluator->validatePlausible(
                                                    code: 'blood_pressure',
                                                    valueText: $get('value_text'),
                                                    systolic: $value,
                                                    diastolic: $get('diastolic'),
                                                );

                                                if ($error !== null) {
                                                    $fail($error);
                                                }
                                            }),
                                        TextInput::make('diastolic')
                                            ->hiddenLabel()
                                            ->placeholder(__('sigcm.consultation.vitals.bp_placeholder_dia'))
                                            ->prefix(__('sigcm.consultation.vitals.diastolic'))
                                            ->numeric()
                                            ->minValue(30)
                                            ->maxValue(160)
                                            ->live(onBlur: true)
                                            ->dehydrated(false)
                                            ->afterStateHydrated(function (TextInput $component, Get $get) use ($evaluator): void {
                                                $parsed = $evaluator->parseBloodPressure(is_string($get('value_text')) ? $get('value_text') : null);
                                                if ($parsed !== null) {
                                                    $component->state($evaluator->formatNumber($parsed['diastolic']));
                                                }
                                            })
                                            ->afterStateUpdated(fn (Get $get, Set $set) => self::syncBloodPressureText($evaluator, $get, $set))
                                            ->required(fn (Get $get): bool => $get('code') === 'blood_pressure' && blank($get('value_text')))
                                            ->rule(fn (Get $get): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($evaluator, $get): void {
                                                if ($get('code') !== 'blood_pressure' || ! is_numeric($value)) {
                                                    return;
                                                }

                                                $error = $evaluator->validatePlausible('diastolic_bp', $value);

                                                if ($error !== null) {
                                                    $fail($error);
                                                }
                                            }),
                                    ]),
                                TextInput::make('value_number')
                                    ->hiddenLabel()
                                    ->numeric()
                                    ->step('0.001')
                                    ->live(onBlur: true)
                                    ->visible(fn (Get $get): bool => $evaluator->isNumeric(is_string($get('code')) ? $get('code') : null))
                                    ->required(fn (Get $get): bool => $evaluator->isNumeric(is_string($get('code')) ? $get('code') : null))
                                    ->rule(fn (Get $get): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($evaluator, $get): void {
                                        $code = $get('code');

                                        if (! is_string($code) || $code === '' || ! $evaluator->isNumeric($code)) {
                                            return;
                                        }

                                        $error = $evaluator->validatePlausible($code, $value);

                                        if ($error !== null) {
                                            $fail($error);
                                        }
                                    }),
                            ]),
                            TextInput::make('unit_code')
                                ->hiddenLabel()
                                ->readOnly()
                                ->dehydrated()
                                ->afterStateHydrated(function (TextInput $component, Get $get) use ($evaluator): void {
                                    $unit = $evaluator->unitFor(is_string($get('code')) ? $get('code') : null);
                                    if ($unit !== null) {
                                        $component->state($unit);
                                    }
                                })
                                ->maxLength(32),
                            TextEntry::make('vital_status')
                                ->hiddenLabel()
                                ->badge()
                                ->color(fn (Get $get): string => self::rowAssessment($evaluator, $get)->color)
                                ->state(fn (Get $get): string => self::rowAssessment($evaluator, $get)->badgeText),
                        ])
                        ->mutateRelationshipDataBeforeCreateUsing(fn (array $data): array => $evaluator->normalizeObservationPayload($data))
                        ->mutateRelationshipDataBeforeSaveUsing(fn (array $data): array => $evaluator->normalizeObservationPayload($data)),
                ]),
        ];
    }

    /**
     * @return list<Component>
     */
    private static function diagnosisAndPlanStepComponents(): array
    {
        return [
            Section::make(__('sigcm.consultation.sections.diagnostic_impression_label'))
                ->schema([
                    Textarea::make('assessment')
                        ->hiddenLabel()
                        ->rows(3)
                        ->columnSpanFull(),
                ]),

            Section::make(__('sigcm.consultation.sections.diagnoses'))
                ->schema([
                    Repeater::make('diagnoses')
                        ->label(__('sigcm.fields.diagnoses_entries'))
                        ->relationship('diagnoses')
                        ->defaultItems(0)
                        ->addActionLabel(__('sigcm.consultation.wizard.add_diagnosis'))
                        ->columns(2)
                        ->schema([
                            TextInput::make('code_system')
                                ->label(__('sigcm.fields.code_system'))
                                ->default('CIE-10')
                                ->maxLength(70),
                            TextInput::make('code')
                                ->label(__('sigcm.fields.code'))
                                ->maxLength(70),
                            TextInput::make('diagnosis_text')
                                ->label(__('sigcm.fields.diagnosis_text'))
                                ->required()
                                ->maxLength(255)
                                ->columnSpanFull(),
                            Select::make('certainty')
                                ->label(__('sigcm.fields.certainty'))
                                ->options([
                                    'suspected' => __('sigcm.ui.infolist.certainties.presumptive'),
                                    'confirmed' => __('sigcm.ui.infolist.certainties.confirmed'),
                                    'ruled_out' => __('sigcm.ui.infolist.certainties.ruled_out'),
                                ])
                                ->default('confirmed')
                                ->native(false)
                                ->required(),
                            Toggle::make('is_primary')
                                ->label(__('sigcm.fields.is_primary'))
                                ->inline(false)
                                ->default(false),
                            Select::make('patient_condition_id')
                                ->label(__('sigcm.fields.patient_condition_link'))
                                ->options(function (Get $get): array {
                                    $patientId = $get('../../patient_id');

                                    return filled($patientId)
                                        ? app(PacienteResumenQuery::class)->conditionOptions((int) $patientId)
                                        : [];
                                })
                                ->searchable()
                                ->nullable()
                                ->columnSpanFull(),
                        ])
                        ->mutateRelationshipDataBeforeCreateUsing(fn (array $data): array => [
                            ...$data,
                            'created_at' => now(),
                        ]),
                ]),

            Section::make(__('sigcm.consultation.sections.management_plan_label'))
                ->schema([
                    Textarea::make('plan')
                        ->hiddenLabel()
                        ->rows(3)
                        ->columnSpanFull(),
                ]),
        ];
    }

    private static function syncBloodPressureText(VitalSignEvaluator $evaluator, Get $get, Set $set): void
    {
        $sys = $get('systolic');
        $dia = $get('diastolic');

        if (is_numeric($sys) && is_numeric($dia)) {
            $set('value_text', $evaluator->formatBloodPressure((float) $sys, (float) $dia));

            return;
        }

        if (blank($sys) && blank($dia)) {
            $set('value_text', null);
        }
    }

    private static function rowAssessment(VitalSignEvaluator $evaluator, Get $get): VitalSignAssessment
    {
        $code = is_string($get('code')) ? $get('code') : '';

        return $evaluator->evaluate(
            code: $code,
            valueNumber: $get('value_number'),
            valueText: $get('value_text'),
            systolic: $get('systolic'),
            diastolic: $get('diastolic'),
        );
    }

    /**
     * @return list<string>
     */
    private static function abnormalMessages(VitalSignEvaluator $evaluator, mixed $observations): array
    {
        if (! is_array($observations)) {
            return [];
        }

        $messages = [];

        foreach ($observations as $row) {
            if (! is_array($row) || blank($row['code'] ?? null)) {
                continue;
            }

            $assessment = $evaluator->evaluate(
                code: (string) $row['code'],
                valueNumber: $row['value_number'] ?? null,
                valueText: $row['value_text'] ?? null,
                systolic: $row['systolic'] ?? null,
                diastolic: $row['diastolic'] ?? null,
            );

            if ($assessment->isAbnormal() && $assessment->alertMessage !== null) {
                $messages[] = $assessment->alertMessage;
            }
        }

        return $messages;
    }
}
