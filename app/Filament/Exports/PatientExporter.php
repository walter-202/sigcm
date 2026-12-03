<?php

declare(strict_types=1);

namespace App\Filament\Exports;

use App\Models\Patient;
use App\Support\Exports\CellValue;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Support\Number;

class PatientExporter extends Exporter
{
    protected static ?string $model = Patient::class;

    /**
     * Mismas columnas y nombres en español que la tabla de pacientes.
     *
     * @return array<int, ExportColumn>
     */
    public static function getColumns(): array
    {
        return [
            ExportColumn::make('id')
                ->label(__('exportaciones.columns.id')),
            ExportColumn::make('full_name')
                ->label(__('exportaciones.columns.full_name'))
                ->preventFormulaInjection(),
            ExportColumn::make('document_type')
                ->label(__('exportaciones.columns.document_type'))
                ->formatStateUsing(fn ($state): string => (string) $state)
                ->preventFormulaInjection(),
            ExportColumn::make('document_number')
                ->label(__('exportaciones.columns.document_number'))
                ->preventFormulaInjection(),
            ExportColumn::make('birth_date')
                ->label(__('exportaciones.columns.birth_date'))
                ->formatStateUsing(fn ($state): string => $state ? $state->format('d/m/Y') : '-'),
            ExportColumn::make('clinicalRecord.id')
                ->label(__('exportaciones.columns.clinical_record'))
                ->formatStateUsing(fn ($state): string => $state ? 'HC-'.str_pad((string) $state, 4, '0', STR_PAD_LEFT) : __('exportaciones.values.without_clinical_record')),
            ExportColumn::make('phone')
                ->label(__('exportaciones.columns.phone'))
                ->formatStateUsing(fn ($state): string => (string) CellValue::phone((string) $state))
                ->preventFormulaInjection(fn (): bool => false),
            ExportColumn::make('is_active')
                ->label(__('exportaciones.columns.is_active'))
                ->formatStateUsing(fn ($state): string => $state ? 'Sí' : 'No'),
            ExportColumn::make('created_at')
                ->label(__('exportaciones.columns.created_at'))
                ->formatStateUsing(fn ($state): string => $state
                    ? $state->timezone((string) config('app.timezone', 'America/La_Paz'))->format('d/m/Y H:i')
                    : '-'),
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
