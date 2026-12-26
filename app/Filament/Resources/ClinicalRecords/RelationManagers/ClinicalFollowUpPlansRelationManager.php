<?php

namespace App\Filament\Resources\ClinicalRecords\RelationManagers;

use App\Actions\Clinical\ProgramarCitaDeControl;
use App\Enums\ConsultationStatus;
use App\Enums\FollowUpStatus;
use App\Filament\Resources\Appointments\AppointmentResource;
use App\Filament\Resources\MedicalConsultations\MedicalConsultationResource;
use App\Models\Appointment;
use App\Models\CareEpisode;
use App\Models\ClinicalRecord;
use App\Models\Doctor;
use App\Models\FollowUpPlan;
use App\Models\MedicalConsultation;
use App\Models\Patient;
use App\Support\Appointments\DoctorSiteAssignment;
use App\Support\Database\PostgresErrorTranslator;
use App\Support\Sites\CurrentSite;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Throwable;

class ClinicalFollowUpPlansRelationManager extends RelationManager
{
    protected static string $relationship = 'followUpPlans';

    protected static bool $isLazy = false;

    protected static ?string $modelLabel = 'Plan de seguimiento';

    protected static ?string $pluralModelLabel = 'Planes de seguimiento';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('sigcm.clinical.all_follow_ups_tab');
    }

    public function isReadOnly(): bool
    {
        $user = Auth::user();

        return ! (($user?->can('create', MedicalConsultation::class) ?? false)
            || ($user?->can('create', Appointment::class) ?? false));
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('originating_consultation_id')
                    ->label(__('sigcm.fields.originating_consultation'))
                    ->options(fn (): array => MedicalConsultation::query()
                        ->with('doctor')
                        ->where('patient_id', $this->resolvePatientId())
                        ->where('status', ConsultationStatus::Signed->value)
                        ->orderByDesc('occurred_at')
                        ->get()
                        ->mapWithKeys(fn (MedicalConsultation $consultation): array => [
                            $consultation->id => "CON-#{$consultation->id} · {$consultation->occurred_at->format('d/m/Y')} · {$consultation->doctor?->full_name}",
                        ])
                        ->all())
                    ->searchable()
                    ->required(),
                Select::make('episode_id')
                    ->label(__('sigcm.fields.care_episode'))
                    ->options(fn (): array => CareEpisode::query()
                        ->whereHas('clinicalRecord', fn (Builder $query): Builder => $query->where('patient_id', $this->resolvePatientId()))
                        ->orderByDesc('opened_at')
                        ->pluck('title', 'id')
                        ->all())
                    ->nullable(),
                DateTimePicker::make('due_at')
                    ->label(__('sigcm.fields.due_at'))
                    ->seconds(false)
                    ->default(now()->addDays(14))
                    ->required(),
                Textarea::make('goal')
                    ->label(__('sigcm.fields.goal'))
                    ->required()
                    ->rows(2)
                    ->columnSpanFull(),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('goal')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with([
                'episode',
                'originatingConsultation.doctor',
                'appointment.medicalConsultation',
                'resultingConsultation',
            ]))
            ->columns([
                TextColumn::make('id')
                    ->label(__('sigcm.fields.plan'))
                    ->formatStateUsing(fn ($state): string => "SEG-#{$state}")
                    ->sortable(),
                TextColumn::make('episode.title')
                    ->label(__('sigcm.fields.episode'))
                    ->placeholder(__('sigcm.ui.infolist.placeholders.no_episode'))
                    ->limit(30),
                TextColumn::make('originating_consultation_id')
                    ->label(__('sigcm.fields.originating_consultation'))
                    ->badge()
                    ->color('info')
                    ->formatStateUsing(fn ($state): string => "CON-#{$state}")
                    ->url(fn (FollowUpPlan $record): ?string => $record->originating_consultation_id
                        ? MedicalConsultationResource::getUrl('view', ['record' => $record->originating_consultation_id])
                        : null),
                TextColumn::make('goal')
                    ->label(__('sigcm.fields.goal'))
                    ->limit(45)
                    ->tooltip(fn (FollowUpPlan $record): string => (string) $record->goal),
                TextColumn::make('due_at')
                    ->label(__('sigcm.fields.due_at'))
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('status')
                    ->label(__('sigcm.fields.status'))
                    ->badge(),
                TextColumn::make('appointment_id')
                    ->label(__('sigcm.fields.linked_appointment'))
                    ->description(fn (FollowUpPlan $record): ?string => $record->appointment?->status->getLabel())
                    ->badge()
                    ->color(fn ($state): string => $state ? 'info' : 'gray')
                    ->formatStateUsing(fn ($state): string => $state ? "CITA-#{$state}" : 'Sin cita')
                    ->url(fn (FollowUpPlan $record): ?string => $record->appointment_id
                        ? AppointmentResource::getUrl('view', ['record' => $record->appointment_id])
                        : null)
                    ->placeholder(__('sigcm.ui.infolist.placeholders.no_appointment')),
                TextColumn::make('resulting_consultation_id')
                    ->label(__('sigcm.fields.resulting_consultation'))
                    ->badge()
                    ->color(fn ($state): string => $state ? 'success' : 'gray')
                    ->formatStateUsing(fn ($state): string => $state ? "CON-#{$state}" : 'Pendiente')
                    ->url(fn (FollowUpPlan $record): ?string => $record->resulting_consultation_id
                        ? MedicalConsultationResource::getUrl('view', ['record' => $record->resulting_consultation_id])
                        : null)
                    ->placeholder(__('sigcm.ui.infolist.placeholders.pending')),
            ])
            ->defaultSort('id', 'desc')
            ->headerActions([
                CreateAction::make()
                    ->label(__('sigcm.actions.new_follow_up'))
                    ->visible(fn (): bool => Auth::user()?->can('create', MedicalConsultation::class) ?? false)
                    ->using(fn (array $data): FollowUpPlan => FollowUpPlan::query()->create([
                        ...$data,
                        'status' => FollowUpStatus::Pending,
                    ])),
            ])
            ->recordActions([
                Action::make('programarCitaControl')
                    ->label(__('sigcm.clinical.schedule_follow_up'))
                    ->icon(Heroicon::OutlinedCalendarDays)
                    ->color('primary')
                    ->visible(fn (FollowUpPlan $record): bool => $record->canScheduleControl()
                        && (Auth::user()?->can('create', Appointment::class) ?? false))
                    ->schema([
                        Select::make('doctor_id')
                            ->label(__('sigcm.fields.doctor'))
                            ->options(fn (FollowUpPlan $record): array => DoctorSiteAssignment::options(
                                Doctor::query(),
                                $record->originatingConsultation?->appointment->site_id ?? $record->appointment->site_id ?? app(CurrentSite::class)->resolveId(),
                            )
                                ->get()
                                ->mapWithKeys(fn (Doctor $doctor): array => [$doctor->id => $doctor->full_name])
                                ->all())
                            ->default(fn (FollowUpPlan $record): ?int => $record->originatingConsultation?->doctor_id)
                            ->required(),
                        DateTimePicker::make('starts_at')
                            ->label(__('sigcm.fields.starts_at'))
                            ->seconds(false)
                            ->default(fn (FollowUpPlan $record) => $record->due_at)
                            ->required(),
                        DateTimePicker::make('ends_at')
                            ->label(__('sigcm.fields.ends_at'))
                            ->seconds(false)
                            ->default(fn (FollowUpPlan $record) => $record->due_at?->copy()->addMinutes(30))
                            ->after('starts_at')
                            ->required(),
                    ])
                    ->action(function (FollowUpPlan $record, array $data): void {
                        $patientId = $this->resolvePatientId();

                        try {
                            app(ProgramarCitaDeControl::class)->handle(
                                $record,
                                patientId: $patientId,
                                doctorId: (int) $data['doctor_id'],
                                actorUserId: Auth::id(),
                                startsAt: (string) $data['starts_at'],
                                endsAt: (string) $data['ends_at'],
                            );

                            Notification::make()->title(__('sigcm.ui.notifications.follow_up_scheduled'))->success()->send();
                        } catch (Throwable $exception) {
                            Notification::make()
                                ->title(__('sigcm.ui.notifications.follow_up_schedule_failed'))
                                ->body(app(PostgresErrorTranslator::class)->message($exception))
                                ->danger()
                                ->send();
                        }
                    }),
                Action::make('atenderControl')
                    ->label(__('sigcm.actions.attend'))
                    ->icon(Heroicon::OutlinedClipboardDocumentCheck)
                    ->color('success')
                    ->visible(fn (FollowUpPlan $record): bool => $record->canAttendControl()
                        && (Auth::user()?->can('update', $record->appointment) ?? false)
                        && Auth::user()->can('create', MedicalConsultation::class))
                    ->url(fn (FollowUpPlan $record): string => MedicalConsultationResource::getUrl('create', [
                        'appointment_id' => $record->appointment_id,
                    ])),
            ]);
    }

    private function resolvePatientId(): int
    {
        $owner = $this->getOwnerRecord();

        if ($owner instanceof ClinicalRecord) {
            return (int) $owner->patient_id;
        }

        if ($owner instanceof Patient) {
            return (int) $owner->id;
        }

        return 0;
    }
}
