<?php

declare(strict_types=1);

namespace Walter\Cobros\Filament\Resources\Notices\Schemas;

use Filament\Infolists\Components\KeyValueEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Walter\Cobros\Enums\WebhookVerdict;
use Walter\Cobros\Filament\Support\SiteContext;
use Walter\Cobros\Models\WebhookCall;

class ReceivedNoticeInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('cobros-filament::notices.sections.notice'))
                    ->columns(3)
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('id')
                            ->label(__('cobros-filament::notices.fields.id'))
                            ->formatStateUsing(fn (int $state): string => "#{$state}"),
                        TextEntry::make('driver')
                            ->label(__('cobros-filament::notices.fields.driver'))
                            ->badge()
                            ->formatStateUsing(fn (string $state): string => (string) __('cobros-filament::notices.drivers.'.$state)),
                        TextEntry::make('site_id')
                            ->label(__('cobros-filament::notices.fields.site'))
                            ->formatStateUsing(fn (?int $state): string => app(SiteContext::class)->name($state)),
                        TextEntry::make('verdict')
                            ->label(__('cobros-filament::notices.fields.verdict'))
                            ->badge()
                            ->formatStateUsing(fn (WebhookVerdict $state): string => (string) __('cobros-filament::notices.verdicts.'.$state->value)),
                        TextEntry::make('external_id')
                            ->label(__('cobros-filament::notices.fields.external_id'))
                            ->placeholder('—'),
                        TextEntry::make('payment_id')
                            ->label(__('cobros-filament::notices.fields.payment'))
                            ->formatStateUsing(fn (?int $state): string => $state ? "#{$state}" : '—'),
                        TextEntry::make('process_attempts')
                            ->label(__('cobros-filament::notices.fields.attempts')),
                        TextEntry::make('created_at')
                            ->label(__('cobros-filament::notices.fields.received_at'))
                            ->dateTime(),
                        TextEntry::make('processed_at')
                            ->label(__('cobros-filament::notices.fields.processed_at'))
                            ->dateTime()
                            ->placeholder(__('cobros-filament::notices.pending')),
                        TextEntry::make('error')
                            ->label(__('cobros-filament::notices.fields.error'))
                            ->placeholder('—')
                            ->columnSpanFull(),
                    ]),

                Section::make(__('cobros-filament::notices.sections.payload'))
                    ->description(__('cobros-filament::notices.payload_help'))
                    ->columnSpanFull()
                    ->schema([
                        KeyValueEntry::make('payload_redacted')
                            ->label(__('cobros-filament::notices.fields.payload'))
                            ->state(fn (WebhookCall $record): array => self::payload($record)),
                    ]),
            ]);
    }

    /**
     * Payload tal como lo guardó el núcleo: ya viene redactado.
     *
     * @return array<string, string>
     */
    private static function payload(WebhookCall $record): array
    {
        /** @var array<string, mixed> $payload */
        $payload = (array) $record->getAttribute('payload_redacted');

        return collect($payload)
            ->map(fn (mixed $value, string $key): string => is_scalar($value) || $value === null
                ? (string) ($value ?? '—')
                : (json_encode($value, JSON_UNESCAPED_UNICODE) ?: '—'))
            ->all();
    }
}
