<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Enums\AppointmentStatus;
use App\Filament\Resources\Appointments\AppointmentResource;
use App\Filament\Resources\Patients\PatientResource;
use App\Models\Appointment;
use App\Queries\EscritorioMedicoQuery;
use App\Support\Sites\ClinicTimezone;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * Agenda del día del médico conectado: pacientes en sala primero, luego
 * confirmadas y pendientes (#22).
 */
class MedicoHoyWidget extends TableWidget
{
    protected static ?int $sort = -3;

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
                    ? app(EscritorioMedicoQuery::class)->todayAppointments($doctorId)
                    : Appointment::query()->whereKey(-1);
            })
            ->heading(__('sigcm.medico_dashboard.today.heading'))
            ->description(__('sigcm.medico_dashboard.today.description'))
            ->poll('30s')
            ->stackedOnMobile()
            ->searchPlaceholder(__('sigcm.medico_dashboard.today.search'))
            ->columns([
                TextColumn::make('starts_at')
                    ->label(__('sigcm.medico_dashboard.columns.time'))
                    ->dateTime('H:i', timezone: fn (): string => app(ClinicTimezone::class)->forCurrentSite()),
                TextColumn::make('patient.full_name')
                    ->label(__('sigcm.fields.patient'))
                    ->searchable(['first_names', 'last_names'])
                    ->color('primary')
                    ->url(fn (Appointment $record): string => PatientResource::getUrl('view', ['record' => $record->patient_id])),
                TextColumn::make('status')
                    ->label(__('sigcm.fields.status'))
                    ->badge(),
                TextColumn::make('wait_minutes')
                    ->label(__('sigcm.medico_dashboard.columns.wait'))
                    ->state(function (Appointment $record): string {
                        $minutes = app(EscritorioMedicoQuery::class)->waitMinutes($record);

                        return $minutes !== null
                            ? (string) __('sigcm.medico_dashboard.wait_minutes', ['minutes' => $minutes])
                            : '—';
                    })
                    ->badge()
                    ->color(fn (Appointment $record): string => $record->currentStatus() === AppointmentStatus::CheckedIn ? 'primary' : 'gray'),
                TextColumn::make('reason')
                    ->label(__('sigcm.fields.reason'))
                    ->limit(60)
                    ->wrap()
                    ->placeholder('-'),
            ])
            ->recordActions([
                AppointmentResource::makeAttendAction(),
                AppointmentResource::makeViewConsultationAction(),
            ])
            ->emptyStateHeading(__('sigcm.medico_dashboard.today.empty_heading'))
            ->emptyStateDescription(__('sigcm.medico_dashboard.today.empty_description'));
    }
}
