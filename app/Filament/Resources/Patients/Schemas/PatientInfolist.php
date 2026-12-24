<?php

namespace App\Filament\Resources\Patients\Schemas;

use App\Enums\AppointmentStatus;
use App\Enums\ConsultationStatus;
use App\Enums\EpisodeStatus;
use App\Filament\Resources\Appointments\AppointmentResource;
use App\Filament\Resources\ClinicalRecords\ClinicalRecordResource;
use App\Filament\Resources\MedicalConsultations\MedicalConsultationResource;
use App\Models\CareEpisode;
use App\Models\ClinicalObservation;
use App\Models\MedicalConsultation;
use App\Models\Patient;
use App\Models\PatientCondition;
use App\Queries\PacienteResumenQuery;
use Filament\Actions\Action;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Lang;

class PatientInfolist
{
    public static function configure(Schema $schema): Schema
    {
        $resumen = app(PacienteResumenQuery::class);

        return $schema
            ->components([
                Grid::make(2)
                    ->schema([
                        Section::make(__('sigcm.patients.cards.last_consultation'))
                            ->icon(Heroicon::OutlinedClipboardDocumentCheck)
                            ->columns(2)
                            ->visible(fn (): bool => self::canViewClinicalData())
                            ->schema([
                                TextEntry::make('last_consultation_date')
                                    ->label(__('sigcm.fields.last_consultation_date'))
                                    ->state(fn (Patient $record): string => $resumen->latestConsultation($record)?->occurred_at?->format('d/m/Y H:i') ?? __('sigcm.ui.infolist.placeholders.no_consultations')),
                                TextEntry::make('last_consultation_status')
                                    ->label(__('sigcm.fields.status'))
                                    ->badge()
                                    ->state(function (Patient $record) use ($resumen): string {
                                        $consultation = $resumen->latestConsultation($record);

                                        return $consultation?->status instanceof ConsultationStatus
                                            ? $consultation->status->getLabel()
                                            : __('sigcm.ui.infolist.placeholders.no_registration');
                                    })
                                    ->color(fn (Patient $record): string => $resumen->latestConsultation($record)?->status === ConsultationStatus::Signed ? 'success' : 'gray'),
                                TextEntry::make('last_consultation_reason')
                                    ->label(__('sigcm.fields.reason'))
                                    ->state(fn (Patient $record): string => $resumen->latestConsultation($record)->chief_complaint ?? '-')
                                    ->columnSpanFull(),
                                TextEntry::make('last_consultation_doctor')
                                    ->label(__('sigcm.fields.doctor'))
                                    ->state(fn (Patient $record): string => $resumen->latestConsultation($record)?->doctor->full_name ?? '-'),
                                TextEntry::make('last_consultation_link')
                                    ->label(__('sigcm.fields.consultation'))
                                    ->state(fn (Patient $record): string => ($consultation = $resumen->latestConsultation($record))
                                        ? __('sigcm.ui.infolist.placeholders.view_consultation', ['id' => $consultation->id])
                                        : '-')
                                    ->color('primary')
                                    ->url(fn (Patient $record): ?string => ($consultation = $resumen->latestConsultation($record))
                                        ? MedicalConsultationResource::getUrl('view', ['record' => $consultation])
                                        : null),
                                TextEntry::make('last_consultation_vitals')
                                    ->label(__('sigcm.consultation.sections.vitals'))
                                    ->badge()
                                    ->color(function (Patient $record) use ($resumen): string {
                                        $consultation = $resumen->latestConsultation($record);

                                        if (! $consultation instanceof MedicalConsultation || $consultation->observations->isEmpty()) {
                                            return 'gray';
                                        }

                                        $hasAbnormal = $consultation->observations->contains(
                                            static fn (ClinicalObservation $obs): bool => $obs->assessment()->isAbnormal(),
                                        );

                                        return $hasAbnormal ? 'warning' : 'success';
                                    })
                                    ->state(function (Patient $record) use ($resumen): array|string {
                                        $consultation = $resumen->latestConsultation($record);

                                        if (! $consultation instanceof MedicalConsultation || $consultation->observations->isEmpty()) {
                                            return (string) __('sigcm.ui.infolist.placeholders.no_vitals');
                                        }

                                        return $consultation->observations
                                            ->map(static function (ClinicalObservation $obs): string {
                                                $assessment = $obs->assessment();
                                                $flag = $assessment->isAbnormal() ? " · {$assessment->badgeText}" : '';

                                                return "{$obs->codeLabel()}: {$obs->formattedValue()} {$obs->unit_code}{$flag}";
                                            })
                                            ->all();
                                    })
                                    ->columnSpanFull(),
                            ]),

                        Section::make(__('sigcm.patients.cards.next_appointment'))
                            ->icon(Heroicon::OutlinedCalendarDays)
                            ->columns(2)
                            ->columnSpan(fn (): int => self::canViewClinicalData() ? 1 : 2)
                            ->schema([
                                TextEntry::make('next_appointment_date')
                                    ->label(__('sigcm.fields.next_appointment_date'))
                                    ->state(fn (Patient $record): string => $resumen->nextAppointment($record)?->starts_at?->format('d/m/Y H:i') ?? __('sigcm.ui.infolist.placeholders.no_active_appointments')),
                                TextEntry::make('next_appointment_status')
                                    ->label(__('sigcm.fields.status'))
                                    ->badge()
                                    ->state(function (Patient $record) use ($resumen): string {
                                        $appointment = $resumen->nextAppointment($record);

                                        return $appointment?->status instanceof AppointmentStatus
                                            ? $appointment->status->getLabel()
                                            : __('sigcm.ui.infolist.placeholders.no_appointment');
                                    })
                                    ->color(fn (Patient $record): string => $resumen->nextAppointment($record)?->status?->getColor() ?? 'gray'),
                                TextEntry::make('next_appointment_reason')
                                    ->label(__('sigcm.fields.reason'))
                                    ->state(fn (Patient $record): string => $resumen->nextAppointment($record)->reason ?? '-')
                                    ->columnSpanFull(),
                                TextEntry::make('next_appointment_doctor')
                                    ->label(__('sigcm.fields.doctor'))
                                    ->state(fn (Patient $record): string => $resumen->nextAppointment($record)?->doctor->full_name ?? '-'),
                                TextEntry::make('next_appointment_link')
                                    ->label(__('sigcm.fields.detail'))
                                    ->state(fn (Patient $record): string => ($appointment = $resumen->nextAppointment($record))
                                        ? __('sigcm.ui.infolist.placeholders.view_appointment', ['id' => $appointment->id])
                                        : '-')
                                    ->color('primary')
                                    ->url(fn (Patient $record): ?string => ($appointment = $resumen->nextAppointment($record))
                                        ? AppointmentResource::getUrl('view', ['record' => $appointment])
                                        : null),
                            ]),
                    ])
                    ->columnSpanFull(),

                Section::make(__('sigcm.patients.cards.clinical_record'))
                    ->icon(Heroicon::OutlinedFolderOpen)
                    ->description(__('sigcm.ui.infolist.placeholders.patient_clinical_summary'))
                    ->visible(fn (): bool => self::canViewClinicalData())
                    ->headerActions([
                        Action::make('abrirExpediente')
                            ->label(__('sigcm.actions.open_clinical_record'))
                            ->icon(Heroicon::OutlinedFolderOpen)
                            ->visible(fn (Patient $record): bool => $record->clinicalRecord !== null)
                            ->url(fn (Patient $record): ?string => $record->clinicalRecord
                                ? ClinicalRecordResource::getUrl('view', ['record' => $record->clinicalRecord])
                                : null),
                    ])
                    ->columns(2)
                    ->schema([
                        TextEntry::make('clinicalRecord.medical_history')
                            ->label(__('sigcm.fields.medical_history'))
                            ->placeholder(__('sigcm.ui.infolist.placeholders.no_history_medical')),
                        TextEntry::make('clinicalRecord.surgical_history')
                            ->label(__('sigcm.fields.surgical_history'))
                            ->placeholder(__('sigcm.ui.infolist.placeholders.no_history_surgical')),
                        TextEntry::make('clinicalRecord.family_history')
                            ->label(__('sigcm.fields.family_history'))
                            ->placeholder(__('sigcm.ui.infolist.placeholders.no_history_family')),
                        TextEntry::make('clinicalRecord.social_history')
                            ->label(__('sigcm.fields.social_history'))
                            ->placeholder(__('sigcm.ui.infolist.placeholders.no_history_social')),
                        RepeatableEntry::make('clinicalRecord.careEpisodes')
                            ->label(__('sigcm.patients.cards.recent_activity'))
                            ->columns(3)
                            ->schema([
                                TextEntry::make('title')
                                    ->label(__('sigcm.fields.episode'))
                                    ->color('primary')
                                    ->url(fn (CareEpisode $record): string => ClinicalRecordResource::getUrl('view', ['record' => $record->clinical_record_id])),
                                TextEntry::make('status')
                                    ->label(__('sigcm.fields.status'))
                                    ->badge()
                                    ->formatStateUsing(fn ($state): string => $state instanceof EpisodeStatus ? $state->getLabel() : (string) $state),
                                TextEntry::make('opened_at')
                                    ->label(__('sigcm.fields.opened_at'))
                                    ->dateTime(),
                                TextEntry::make('linked_conditions')
                                    ->label(__('sigcm.patients.conditions_tab'))
                                    ->state(fn (CareEpisode $record): string => $record->conditions->isEmpty()
                                        ? __('sigcm.ui.infolist.placeholders.no_linked_conditions')
                                        : $record->conditions->map(fn (PatientCondition $c): string => ($c->code ? "{$c->code} · " : '').$c->display)->implode(', ')),
                                TextEntry::make('linked_consultations')
                                    ->label(__('sigcm.fields.consultation'))
                                    ->state(fn (CareEpisode $record): string => $record->consultations->isEmpty()
                                        ? __('sigcm.ui.infolist.placeholders.view_consultation', ['id' => $record->opening_consultation_id])
                                        : $record->consultations->map(static function (MedicalConsultation $c): string {
                                            $relationType = (string) ($c->pivot->relation_type ?? '');
                                            $label = $relationType !== '' && Lang::has("sigcm.episodes.relation_types.{$relationType}")
                                                ? (string) __("sigcm.episodes.relation_types.{$relationType}")
                                                : $relationType;

                                            return $label !== '' ? "#{$c->id} ({$label})" : "#{$c->id}";
                                        })->implode(', '))
                                    ->columnSpan(2),
                            ])
                            ->placeholder(__('sigcm.ui.infolist.placeholders.record_opens_on_sign'))
                            ->columnSpanFull(),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    /**
     * Datos clínicos (última consulta, antecedentes, episodios) solo para roles
     * clínicos. Recepción ve identificación, contacto y su próxima cita.
     */
    private static function canViewClinicalData(): bool
    {
        return auth()->user()?->can('ViewAny:ClinicalRecord') ?? false;
    }
}
