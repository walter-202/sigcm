<?php

declare(strict_types=1);

namespace App\Filament\Exports;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Support\Number;

class AppointmentExporter extends Exporter
{
    protected static ?string $model = Appointment::class;

    /**
     * Mismas columnas y nombres en español que la tabla de citas.
     *
     * @return array<int, ExportColumn>
     */
    public static function getColumns(): array
    {
        return [
            ExportColumn::make('id')
                ->label(__('exportaciones.columns.id')),
            ExportColumn::make('patient.full_name')
                ->label(__('exportaciones.columns.patient'))
                ->preventFormulaInjection(),
            ExportColumn::make('doctor.full_name')
                ->label(__('exportaciones.columns.doctor'))
                ->preventFormulaInjection(),
            ExportColumn::make('starts_at')
                ->label(__('exportaciones.columns.starts_at'))
                ->formatStateUsing(fn ($state): string => $state
                    ? $state->timezone((string) config('app.timezone', 'America/La_Paz'))->format('d/m/Y H:i')
                    : '-'),
            ExportColumn::make('ends_at')
                ->label(__('exportaciones.columns.ends_at'))
                ->formatStateUsing(fn ($state): string => $state
                    ? $state->timezone((string) config('app.timezone', 'America/La_Paz'))->format('d/m/Y H:i')
                    : '-'),
            ExportColumn::make('status')
                ->label(__('exportaciones.columns.status'))
                ->formatStateUsing(fn ($state): string => $state instanceof AppointmentStatus
                    ? $state->getLabel()
                    : (AppointmentStatus::tryFrom((string) $state)?->getLabel() ?? (string) $state)),
            ExportColumn::make('medicalConsultation.id')
                ->label(__('exportaciones.columns.consultation'))
                ->formatStateUsing(fn ($state): string => $state
                    ? "Consulta #{$state}"
                    : __('exportaciones.values.without_consultation')),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        return __('exportaciones.notifications.export_completed_body', [
            'count' => Number::format($export->successful_rows),
        ]);
    }

    public static function getCompletedNotificationTitle(Export $export): string
    {
        return __('exportaciones.notifications.export_completed');
    }
}
