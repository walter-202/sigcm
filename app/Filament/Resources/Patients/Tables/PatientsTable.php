<?php

namespace App\Filament\Resources\Patients\Tables;

use App\Enums\DocumentType;
use App\Enums\Sex;
use App\Filament\Exports\PatientExporter;
use App\Models\Patient;
use Filament\Actions\EditAction;
use Filament\Actions\ExportAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class PatientsTable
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
                TextColumn::make('full_name')
                    ->label(__('sigcm.fields.full_name'))
                    ->wrap()
                    ->searchable(['first_names', 'last_names'])
                    ->sortable(['last_names', 'first_names']),
                TextColumn::make('document_type')
                    ->label(__('sigcm.fields.document_type_short'))
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn (?string $state): string => DocumentType::tryFrom((string) $state)?->shortLabel() ?? '-')
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('document_number')
                    ->label(__('sigcm.fields.document'))
                    ->formatStateUsing(fn (?string $state, Patient $record): string => filled($state)
                        ? (filled($record->document_type) ? "{$record->document_type}-{$state}" : $state)
                        : '-')
                    ->searchable()
                    ->placeholder('-'),
                TextColumn::make('birth_date')
                    ->label(__('sigcm.fields.birth_date'))
                    ->date()
                    ->sortable()
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('clinicalRecord.id')
                    ->label(__('sigcm.fields.clinical_record'))
                    ->badge()
                    ->formatStateUsing(fn ($state): string => $state ? 'HC-'.str_pad((string) $state, 4, '0', STR_PAD_LEFT) : 'Sin historia')
                    ->color(fn ($state): string => $state ? 'success' : 'gray')
                    ->placeholder('Sin historia'),
                TextColumn::make('phone')
                    ->label(__('sigcm.fields.phone'))
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('sex')
                    ->label(__('sigcm.fields.sex'))
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn (?string $state): string => Sex::tryFrom((string) $state)?->getLabel() ?? '-')
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('is_active')
                    ->label(__('sigcm.fields.active'))
                    ->boolean(),
                TextColumn::make('created_at')
                    ->label(__('sigcm.fields.registered_at'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                TernaryFilter::make('is_active')
                    ->label(__('sigcm.fields.active')),
                SelectFilter::make('document_type')
                    ->label(__('sigcm.fields.document_type'))
                    ->options(DocumentType::class),
                TernaryFilter::make('has_clinical_record')
                    ->label(__('sigcm.fields.has_clinical_record'))
                    ->queries(
                        true: fn ($query) => $query->whereHas('clinicalRecord'),
                        false: fn ($query) => $query->whereDoesntHave('clinicalRecord'),
                    ),
            ])
            ->headerActions([
                ExportAction::make('exportarPacientes')
                    ->label(__('exportaciones.actions.export_patients'))
                    ->exporter(PatientExporter::class),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ]);
    }
}
