<?php

declare(strict_types=1);

namespace App\Filament\Resources\MedicalConsultations\Schemas;

use App\Models\ClinicalObservation;
use App\Models\ConsultationDiagnosis;
use App\Models\MedicalConsultation;
use App\Models\PatientAllergy;
use App\Models\PatientCondition;
use App\Models\PatientMedication;
use App\Models\Prescription;
use App\Queries\ContextoClinicoPacienteQuery;
use App\Support\Sites\ClinicTimezone;
use Filament\Actions\Action;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;

/**
 * Columna lateral reactiva con antecedentes, alergias, medicación, signos
 * previos y últimas 3 consultas firmadas con detalle en slide-over (#23).
 */
final class PatientClinicalContext
{
    public static function make(): Section
    {
        return Section::make(__('sigcm.consultation.context_panel.heading'))
            ->description(__('sigcm.consultation.context_panel.description'))
            ->icon(Heroicon::OutlinedUserCircle)
            ->collapsible()
            ->columnSpan(['default' => 12, 'lg' => 4])
            ->schema([
                Callout::make(__('sigcm.consultation.context_panel.no_patient_heading'))
                    ->info()
                    ->icon(Heroicon::OutlinedInformationCircle)
                    ->description(__('sigcm.consultation.context_panel.no_patient_body'))
                    ->visible(fn (Get $get): bool => blank($get('patient_id'))),

                Callout::make(function (Get $get, ?MedicalConsultation $record): string {
                    $context = self::resolve($get, $record);

                    return ($context['has_severe_allergy'] ?? false)
                        ? __('sigcm.consultation.context_panel.severe_allergy_heading')
                        : __('sigcm.consultation.context_panel.active_allergy_heading');
                })
                    ->status(fn (Get $get, ?MedicalConsultation $record): string => (self::resolve($get, $record)['has_severe_allergy'] ?? false)
                        ? 'danger'
                        : 'warning')
                    ->icon(Heroicon::OutlinedExclamationTriangle)
                    ->visible(fn (Get $get, ?MedicalConsultation $record): bool => filled($get('patient_id'))
                        && (self::resolve($get, $record)['allergies'] ?? collect())->isNotEmpty())
                    ->description(function (Get $get, ?MedicalConsultation $record): ?string {
                        $context = self::resolve($get, $record);
                        $allergies = $context['allergies'] ?? collect();

                        if ($allergies->isEmpty()) {
                            return null;
                        }

                        return $allergies->map(static function (PatientAllergy $allergy): string {
                            $substance = (string) $allergy->getAttribute('substance');
                            $severity = $allergy->getAttribute('severity');
                            $reaction = $allergy->getAttribute('reaction');

                            $label = filled($severity)
                                ? "{$substance} (".__("enums.allergy_severity.{$severity}").')'
                                : $substance;

                            return filled($reaction) ? "{$label}: {$reaction}" : $label;
                        })->implode(' · ');
                    }),

                TextEntry::make('context_record_code')
                    ->label(__('sigcm.fields.clinical_record'))
                    ->badge()
                    ->color('success')
                    ->visible(fn (Get $get): bool => filled($get('patient_id')))
                    ->state(fn (Get $get, ?MedicalConsultation $record): string => self::resolve($get, $record)['record_code']
                        ?? (string) __('sigcm.patients.no_record')),

                TextEntry::make('context_allergies')
                    ->label(__('sigcm.patients.cards.active_allergies'))
                    ->badge()
                    ->visible(fn (Get $get): bool => filled($get('patient_id')))
                    ->color(function (Get $get, ?MedicalConsultation $record): string {
                        $context = self::resolve($get, $record);

                        if ($context === null || $context['allergies']->isEmpty()) {
                            return 'gray';
                        }

                        return $context['has_severe_allergy'] ? 'danger' : 'warning';
                    })
                    ->state(function (Get $get, ?MedicalConsultation $record): array|string {
                        $context = self::resolve($get, $record);

                        if ($context === null || $context['allergies']->isEmpty()) {
                            return (string) __('sigcm.patients.no_allergies');
                        }

                        return $context['allergies']->map(static function (PatientAllergy $allergy): string {
                            $substance = (string) $allergy->getAttribute('substance');
                            $severity = $allergy->getAttribute('severity');

                            return filled($severity)
                                ? "{$substance} (".__("enums.allergy_severity.{$severity}").')'
                                : $substance;
                        })->all();
                    }),

                TextEntry::make('context_conditions')
                    ->label(__('sigcm.consultation.context_panel.chronic_conditions'))
                    ->badge()
                    ->color(fn (Get $get, ?MedicalConsultation $record): string => (self::resolve($get, $record)['conditions'] ?? collect())->isNotEmpty() ? 'warning' : 'gray')
                    ->visible(fn (Get $get): bool => filled($get('patient_id')))
                    ->state(function (Get $get, ?MedicalConsultation $record): array|string {
                        $context = self::resolve($get, $record);

                        if ($context === null || $context['conditions']->isEmpty()) {
                            return (string) __('sigcm.patients.no_conditions');
                        }

                        return $context['conditions']
                            ->take(6)
                            ->map(static fn (PatientCondition $condition): string => ($condition->code ? "{$condition->code} · " : '').$condition->display)
                            ->all();
                    }),

                TextEntry::make('context_medications')
                    ->label(__('sigcm.consultation.context_panel.habitual_medications'))
                    ->badge()
                    ->color(fn (Get $get, ?MedicalConsultation $record): string => (self::resolve($get, $record)['medications'] ?? collect())->isNotEmpty() ? 'info' : 'gray')
                    ->visible(fn (Get $get): bool => filled($get('patient_id')))
                    ->state(function (Get $get, ?MedicalConsultation $record): array|string {
                        $context = self::resolve($get, $record);

                        if ($context === null || $context['medications']->isEmpty()) {
                            return (string) __('sigcm.consultation.context_panel.no_medications');
                        }

                        return $context['medications']
                            ->take(6)
                            ->map(static function (PatientMedication $medication): string {
                                $details = array_filter([
                                    (string) $medication->getAttribute('medication_name'),
                                    (string) ($medication->getAttribute('dose') ?? ''),
                                    (string) ($medication->getAttribute('frequency') ?? ''),
                                ]);

                                return implode(' · ', $details);
                            })
                            ->all();
                    }),

                TextEntry::make('context_previous_vitals')
                    ->label(function (Get $get, ?MedicalConsultation $record): string {
                        $date = self::resolve($get, $record)['previous_vitals_date'] ?? null;

                        return $date !== null
                            ? __('sigcm.consultation.context_panel.previous_vitals')." ({$date})"
                            : __('sigcm.consultation.context_panel.previous_vitals');
                    })
                    ->badge()
                    ->color('gray')
                    ->visible(fn (Get $get): bool => filled($get('patient_id')))
                    ->state(function (Get $get, ?MedicalConsultation $record): array|string {
                        $vitals = self::resolve($get, $record)['previous_vitals'] ?? [];

                        if ($vitals === []) {
                            return (string) __('sigcm.consultation.context_panel.no_previous_vitals');
                        }

                        return array_map(static function (array $row): string {
                            /** @var ClinicalObservation $obs */
                            $obs = $row['observation'];
                            $assessment = $row['assessment'];
                            $flag = $assessment->isAbnormal() ? " [{$assessment->badgeText}]" : '';

                            return "{$obs->codeLabel()}: {$obs->formattedValue()} {$obs->unit_code}{$flag}";
                        }, $vitals);
                    }),

                Section::make(__('sigcm.consultation.context_panel.recent_consultations'))
                    ->compact()
                    ->visible(fn (Get $get): bool => filled($get('patient_id')))
                    ->schema([
                        TextEntry::make('no_recent_consultations')
                            ->hiddenLabel()
                            ->color('gray')
                            ->visible(fn (Get $get, ?MedicalConsultation $record): bool => (self::resolve($get, $record)['recent_consultations'] ?? collect())->isEmpty())
                            ->state(fn (): string => (string) __('sigcm.consultation.context_panel.no_recent_consultations')),

                        ...array_map(static fn (int $index): TextEntry => self::recentConsultationEntry($index), [0, 1, 2]),
                    ]),
            ]);
    }

    private static function recentConsultationEntry(int $index): TextEntry
    {
        return TextEntry::make("recent_consultation_{$index}")
            ->hiddenLabel()
            ->visible(fn (Get $get, ?MedicalConsultation $record): bool => self::recentConsultationAt($get, $record, $index) instanceof MedicalConsultation)
            ->state(function (Get $get, ?MedicalConsultation $record) use ($index): string {
                $consultation = self::recentConsultationAt($get, $record, $index);

                if (! $consultation instanceof MedicalConsultation) {
                    return '';
                }

                $tz = app(ClinicTimezone::class)->forCurrentSite();
                $date = $consultation->occurred_at->setTimezone($tz)->format('d/m/Y H:i');
                $diagnosis = app(ContextoClinicoPacienteQuery::class)->primaryDiagnosisLabel($consultation);

                return "{$date} · {$consultation->chief_complaint} — {$diagnosis}";
            })
            ->belowContent([
                Action::make("verConsultaPrevia{$index}")
                    ->label(__('sigcm.consultation.context_panel.open_detail'))
                    ->icon(Heroicon::OutlinedEye)
                    ->slideOver()
                    ->modalSubmitAction(false)
                    ->modalHeading(function (Get $get, ?MedicalConsultation $record) use ($index): string {
                        $consultation = self::recentConsultationAt($get, $record, $index);

                        return (string) __('sigcm.consultation.context_panel.slide_heading', [
                            'id' => $consultation instanceof MedicalConsultation ? $consultation->id : '',
                        ]);
                    })
                    ->schema(function (Get $get, ?MedicalConsultation $record) use ($index): array {
                        $consultation = self::recentConsultationAt($get, $record, $index);

                        return $consultation instanceof MedicalConsultation
                            ? self::slideOverComponents($consultation)
                            : [];
                    }),
            ]);
    }

    /**
     * @return list<Component>
     */
    private static function slideOverComponents(MedicalConsultation $consultation): array
    {
        $tz = app(ClinicTimezone::class)->forCurrentSite();

        return [
            Section::make(__('sigcm.consultation.sections.header'))
                ->compact()
                ->columns(2)
                ->schema([
                    TextEntry::make('occurred_at')
                        ->label(__('sigcm.fields.occurred_at'))
                        ->state($consultation->occurred_at->setTimezone($tz)->format('d/m/Y H:i')),
                    TextEntry::make('doctor')
                        ->label(__('sigcm.fields.attending_doctor'))
                        ->state($consultation->doctor->full_name ?? '-'),
                ]),

            Section::make(__('sigcm.consultation.sections.clinical_note'))
                ->compact()
                ->schema([
                    TextEntry::make('chief_complaint')
                        ->label(__('sigcm.consultation.sections.anamnesis_label'))
                        ->state($consultation->chief_complaint ?: '-'),
                    TextEntry::make('subjective')
                        ->label(__('sigcm.consultation.sections.subjective_label'))
                        ->state($consultation->subjective ?: '-'),
                    TextEntry::make('objective')
                        ->label(__('sigcm.consultation.sections.physical_exam_label'))
                        ->state($consultation->objective ?: '-'),
                    TextEntry::make('assessment')
                        ->label(__('sigcm.consultation.sections.diagnostic_impression_label'))
                        ->state($consultation->assessment ?: '-'),
                    TextEntry::make('plan')
                        ->label(__('sigcm.consultation.sections.management_plan_label'))
                        ->state($consultation->plan ?: '-'),
                ]),

            Section::make(__('sigcm.consultation.sections.vitals'))
                ->compact()
                ->schema([
                    RepeatableEntry::make('slide_observations')
                        ->hiddenLabel()
                        ->columns(3)
                        ->state($consultation->observations->all())
                        ->schema([
                            TextEntry::make('param')
                                ->label(__('sigcm.fields.parameter'))
                                ->state(fn (ClinicalObservation $record): string => $record->codeLabel()),
                            TextEntry::make('val')
                                ->label(__('sigcm.fields.value'))
                                ->state(fn (ClinicalObservation $record): string => trim("{$record->formattedValue()} {$record->unit_code}")),
                            TextEntry::make('flag')
                                ->label(__('sigcm.fields.status'))
                                ->badge()
                                ->color(fn (ClinicalObservation $record): string => $record->assessment()->color)
                                ->state(fn (ClinicalObservation $record): string => $record->assessment()->badgeText),
                        ])
                        ->placeholder(__('sigcm.ui.infolist.placeholders.no_vitals')),
                ]),

            Section::make(__('sigcm.consultation.sections.diagnoses'))
                ->compact()
                ->schema([
                    RepeatableEntry::make('slide_diagnoses')
                        ->hiddenLabel()
                        ->columns(3)
                        ->state($consultation->diagnoses->all())
                        ->schema([
                            TextEntry::make('code_badge')
                                ->label(__('sigcm.fields.code'))
                                ->badge()
                                ->state(fn (ConsultationDiagnosis $record): string => filled($record->code)
                                    ? "{$record->code_system}: {$record->code}"
                                    : (string) __('sigcm.ui.infolist.placeholders.no_code')),
                            TextEntry::make('diagnosis_text')
                                ->label(__('sigcm.fields.diagnosis_text'))
                                ->state(fn (ConsultationDiagnosis $record): string => (string) $record->diagnosis_text),
                            IconEntry::make('is_primary')
                                ->label(__('sigcm.fields.is_primary'))
                                ->boolean()
                                ->state(fn (ConsultationDiagnosis $record): bool => (bool) $record->is_primary),
                        ])
                        ->placeholder(__('sigcm.ui.infolist.placeholders.no_diagnoses')),
                ]),

            Section::make(__('sigcm.consultation.context_panel.prescriptions_label'))
                ->compact()
                ->visible($consultation->prescriptions->isNotEmpty())
                ->schema([
                    TextEntry::make('slide_prescriptions')
                        ->hiddenLabel()
                        ->badge()
                        ->color('info')
                        ->state($consultation->prescriptions->map(function (Prescription $prescription): string {
                            $meds = $prescription->items->pluck('medication_name')->filter()->implode(', ');

                            return $meds !== '' ? "REC-#{$prescription->id}: {$meds}" : "REC-#{$prescription->id}";
                        })->all()),
                ]),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function resolve(Get $get, ?MedicalConsultation $record): ?array
    {
        $patientId = filled($get('patient_id')) ? (int) $get('patient_id') : null;

        return app(ContextoClinicoPacienteQuery::class)->forPatient(
            $patientId,
            $record?->getKey() !== null ? (int) $record->getKey() : null,
        );
    }

    private static function recentConsultationAt(Get $get, ?MedicalConsultation $record, int $index): ?MedicalConsultation
    {
        $context = self::resolve($get, $record);

        if ($context === null) {
            return null;
        }

        $item = $context['recent_consultations']->values()->get($index);

        return $item instanceof MedicalConsultation ? $item : null;
    }
}
