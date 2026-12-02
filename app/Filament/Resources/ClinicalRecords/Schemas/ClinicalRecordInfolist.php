<?php

namespace App\Filament\Resources\ClinicalRecords\Schemas;

use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ClinicalRecordInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('sigcm.ui.infolist.sections.clinical_record'))
                    ->columns(2)
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('id')
                            ->label(__('sigcm.fields.clinical_record'))
                            ->numeric(),
                        TextEntry::make('patient.full_name')
                            ->label(__('sigcm.fields.patient')),
                        TextEntry::make('opened_from_consultation_id')
                            ->label(__('sigcm.fields.opened_from_consultation'))
                            ->badge()
                            ->formatStateUsing(fn ($state): string => "Consulta #{$state}")
                            ->color('success'),
                        TextEntry::make('opened_at')
                            ->label(__('sigcm.fields.opened_at'))
                            ->dateTime(),
                    ]),

                Section::make(__('sigcm.ui.infolist.sections.longitudinal_history'))
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('medical_history')
                            ->label(__('sigcm.fields.medical_history'))
                            ->placeholder(__('sigcm.ui.infolist.placeholders.no_records'))
                            ->columnSpanFull(),
                        TextEntry::make('surgical_history')
                            ->label(__('sigcm.fields.surgical_history'))
                            ->placeholder(__('sigcm.ui.infolist.placeholders.no_records'))
                            ->columnSpanFull(),
                        TextEntry::make('family_history')
                            ->label(__('sigcm.fields.family_history'))
                            ->placeholder(__('sigcm.ui.infolist.placeholders.no_records'))
                            ->columnSpanFull(),
                        TextEntry::make('social_history')
                            ->label(__('sigcm.fields.social_history'))
                            ->placeholder(__('sigcm.ui.infolist.placeholders.no_records'))
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}
