<?php

declare(strict_types=1);

namespace App\Filament\Exports;

use App\Models\AuditEvent;
use App\Support\Audit\AuditSummary;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Support\Number;

class AuditEventExporter extends Exporter
{
    protected static ?string $model = AuditEvent::class;

    /**
     * Mismas columnas y nombres en español que la tabla de bitácora.
     *
     * @return array<int, ExportColumn>
     */
    public static function getColumns(): array
    {
        return [
            ExportColumn::make('id')
                ->label(__('exportaciones.columns.id'))
                ->formatStateUsing(fn ($state): string => "#{$state}"),
            ExportColumn::make('operation')
                ->label(__('exportaciones.columns.operation'))
                ->preventFormulaInjection(),
            ExportColumn::make('entity_name')
                ->label(__('exportaciones.columns.entity_name'))
                ->formatStateUsing(fn (AuditEvent $record): string => $record->entity_label)
                ->preventFormulaInjection(),
            ExportColumn::make('entity_id')
                ->label(__('exportaciones.columns.entity_id'))
                ->formatStateUsing(fn ($state): string => "#{$state}"),
            ExportColumn::make('actor.email')
                ->label(__('exportaciones.columns.actor'))
                ->formatStateUsing(fn ($state): string => $state ?? __('exportaciones.values.system_actor'))
                ->preventFormulaInjection(),
            ExportColumn::make('changed_fields')
                ->label(__('exportaciones.columns.changed_fields'))
                ->state(fn (AuditEvent $record): string => AuditSummary::inline($record->changed_fields))
                ->preventFormulaInjection(),
            ExportColumn::make('occurred_at')
                ->label(__('exportaciones.columns.occurred_at'))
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
