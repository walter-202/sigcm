<?php

namespace App\Filament\Resources\AuditEvents\Schemas;

use App\Models\AuditEvent;
use App\Support\Audit\AuditSummary;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class AuditEventInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('sigcm.ui.infolist.sections.audit_detail'))
                    ->columns(3)
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('id')
                            ->label(__('sigcm.fields.id'))
                            ->formatStateUsing(fn ($state): string => "#{$state}"),
                        TextEntry::make('operation')
                            ->label(__('sigcm.fields.operation'))
                            ->badge()
                            ->color(fn (string $state): string => match ($state) {
                                'SIGN' => 'success',
                                'INSERT' => 'info',
                                'UPDATE' => 'warning',
                                'AMEND' => 'primary',
                                'DELETE' => 'danger',
                                default => 'gray',
                            }),
                        TextEntry::make('occurred_at')
                            ->label(__('sigcm.fields.date_time'))
                            ->dateTime(),
                        TextEntry::make('entity_name')
                            ->label(__('sigcm.fields.entity'))
                            ->state(fn (AuditEvent $record): string => $record->entity_label)
                            ->badge()
                            ->color('gray'),
                        TextEntry::make('entity_id')
                            ->label(__('sigcm.fields.entity_id'))
                            ->formatStateUsing(fn ($state): string => "#{$state}"),
                        TextEntry::make('actor_display')
                            ->label(__('sigcm.fields.actor'))
                            ->state(fn (AuditEvent $record): string => $record->actor
                                ? "{$record->actor->name} ({$record->actor->email})"
                                : __('sigcm.ui.audit.system_actor')),
                    ]),

                Section::make(__('sigcm.ui.infolist.sections.audit_metadata'))
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('changed_fields')
                            ->label(__('sigcm.fields.changed_fields'))
                            ->state(fn (AuditEvent $record): string => implode("\n", AuditSummary::lines($record->changed_fields)))
                            ->listWithLineBreaks()
                            ->bulleted()
                            ->placeholder('—')
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}
