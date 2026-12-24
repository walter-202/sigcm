<?php

namespace App\Filament\Resources\Appointments\Tables;

use App\Enums\AppointmentStatus;
use App\Filament\Exports\AppointmentExporter;
use App\Filament\Resources\Appointments\AppointmentResource;
use App\Filament\Resources\MedicalConsultations\MedicalConsultationResource;
use App\Models\Appointment;
use App\Support\Sites\ClinicTimezone;
use Filament\Actions\EditAction;
use Filament\Actions\ExportAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class AppointmentsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')
                    ->label(__('sigcm.fields.id'))
                    ->numeric()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('patient.full_name')
                    ->label(__('sigcm.fields.patient'))
                    ->wrap()
                    ->searchable(['first_names', 'last_names']),
                TextColumn::make('doctor.full_name')
                    ->label(__('sigcm.fields.doctor'))
                    ->limit(26)
                    ->searchable(['first_names', 'last_names']),
                TextColumn::make('starts_at')
                    ->label(__('sigcm.fields.schedule_slot'))
                    ->state(function (Appointment $record): string {
                        $tz = app(ClinicTimezone::class)->forCurrentSite();
                        $start = $record->starts_at->setTimezone($tz)->format('d/m/Y H:i');
                        $end = $record->ends_at->setTimezone($tz)->format('H:i');

                        return "{$start}–{$end}";
                    })
                    ->sortable(),
                TextColumn::make('ends_at')
                    ->label(__('sigcm.fields.ends_at'))
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('status')
                    ->label(__('sigcm.fields.status'))
                    ->badge()
                    ->sortable(),
                TextColumn::make('medicalConsultation.id')
                    ->label(__('sigcm.fields.consultation'))
                    ->badge()
                    ->formatStateUsing(fn ($state): string => $state ? "Consulta #{$state}" : 'Sin consulta')
                    ->color(fn ($state): string => $state ? 'success' : 'gray')
                    ->url(fn (Appointment $record): ?string => $record->medicalConsultation !== null
                        ? MedicalConsultationResource::getUrl('view', ['record' => $record->medicalConsultation])
                        : null)
                    ->placeholder('Sin consulta'),
            ])
            ->defaultSort('starts_at', 'desc')
            ->filters([
                SelectFilter::make('status')
                    ->label(__('sigcm.fields.status'))
                    ->options(AppointmentStatus::class),
                SelectFilter::make('doctor_id')
                    ->label(__('sigcm.fields.doctor'))
                    ->relationship('doctor', 'last_names'),
            ])
            ->headerActions([
                ExportAction::make('exportarCitas')
                    ->label(__('exportaciones.actions.export_appointments'))
                    ->exporter(AppointmentExporter::class),
            ])
            ->recordActions([
                AppointmentResource::makeAttendAction(),
                AppointmentResource::makeChargeAction(),
                AppointmentResource::makeViewConsultationAction(),
                ViewAction::make(),
                EditAction::make(),
                AppointmentResource::makeRescheduleAction(),
            ]);
    }
}
