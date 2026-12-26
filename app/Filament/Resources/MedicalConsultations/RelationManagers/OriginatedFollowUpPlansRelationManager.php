<?php

namespace App\Filament\Resources\MedicalConsultations\RelationManagers;

use App\Actions\Clinical\ProgramarCitaDeControl;
use App\Enums\FollowUpStatus;
use App\Models\Appointment;
use App\Models\CareEpisode;
use App\Models\Doctor;
use App\Models\FollowUpPlan;
use App\Models\MedicalConsultation;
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

class OriginatedFollowUpPlansRelationManager extends RelationManager
{
    protected static string $relationship = 'originatedFollowUpPlans';

    protected static bool $isLazy = false;

    protected static ?string $modelLabel = 'Plan de seguimiento';

    protected static ?string $pluralModelLabel = 'Planes de seguimiento';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('sigcm.clinical.follow_ups_tab');
    }

    public function isReadOnly(): bool
    {
        return ! (Auth::user()?->can('create', $this->getOwnerRecord()::class) ?? false);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('episode_id')
                    ->label(__('sigcm.fields.care_episode'))
                    ->options(function (): array {
                        $consultation = $this->getOwnerRecord();

                        if (! $consultation instanceof MedicalConsultation) {
                            return [];
                        }

                        return CareEpisode::query()
                            ->whereHas('clinicalRecord', fn (Builder $query): Builder => $query->where('patient_id', $consultation->patient_id))
                            ->orderByDesc('opened_at')
                            ->pluck('title', 'id')
                            ->all();
                    })
                    ->required(),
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
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['episode', 'appointment.medicalConsultation', 'resultingConsultation']))
            ->columns([
                TextColumn::make('id')
                    ->label(__('sigcm.fields.plan'))
                    ->formatStateUsing(fn ($state): string => "SEG-#{$state}")
                    ->sortable(),
                TextColumn::make('episode.title')
                    ->label(__('sigcm.fields.episode')),
                TextColumn::make('goal')
                    ->label(__('sigcm.fields.goal'))
                    ->limit(40),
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
                    ->formatStateUsing(fn ($state): string => $state ? "CITA-#{$state}" : 'Sin cita')
                    ->placeholder(__('sigcm.ui.infolist.placeholders.no_appointment')),
            ])
            ->defaultSort('id', 'desc')
            ->headerActions([
                CreateAction::make()
                    ->label(__('sigcm.actions.new_follow_up'))
                    ->mutateDataUsing(fn (array $data): array => [
                        ...$data,
                        'status' => FollowUpStatus::Pending,
                    ]),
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
                            ->default(function (): ?int {
                                $consultation = $this->getOwnerRecord();

                                return $consultation instanceof MedicalConsultation ? $consultation->doctor_id : null;
                            })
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
                        $consultation = $this->getOwnerRecord();

                        if (! $consultation instanceof MedicalConsultation) {
                            return;
                        }

                        try {
                            app(ProgramarCitaDeControl::class)->handle(
                                $record,
                                patientId: $consultation->patient_id,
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
            ]);
    }
}
