<?php

declare(strict_types=1);

namespace Walter\Cobros\Filament\Resources\Notices\Schemas;

use Filament\Infolists\Components\KeyValueEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;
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
                            ->state(fn (WebhookCall $record): string => self::sanitizedError($record))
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
     * Claves del aviso que la UI puede pintar.
     *
     * El núcleo redacta con una lista negra; aquí se aplica una **lista blanca**
     * para no depender de que esa lista negra conozca todos los nombres que usa
     * cada banco (`payerName`, `documentNumber`, `email`, `phone`, cuenta…).
     *
     * @var list<string>
     */
    public const array VISIBLE_KEYS = [
        'qrId',
        'qr_id',
        'transactionId',
        'transaction_id',
        'amount',
        'currency',
        'status',
        'statusQrCode',
        'status_qr_code',
        'responseCode',
        'response_code',
        'reference',
        'payment',
    ];

    /**
     * Claves visibles dentro de `payment[]` (mismas que arriba, sin anidar).
     *
     * @var list<string>
     */
    public const array VISIBLE_PAYMENT_KEYS = [
        'amount',
        'currency',
        'status',
        'transactionId',
        'transaction_id',
        'reference',
        'paymentDate',
        'payment_date',
    ];

    /**
     * Payload filtrado por lista blanca, ya como texto para la vista.
     *
     * @return array<string, string>
     */
    private static function payload(WebhookCall $record): array
    {
        /** @var array<string, mixed> $payload */
        $payload = (array) $record->getAttribute('payload_redacted');

        $visible = array_intersect_key($payload, array_flip(self::VISIBLE_KEYS));

        $clean = [];

        foreach ($visible as $key => $value) {
            if ($key === 'payment' && is_array($value)) {
                $clean['payment'] = (string) json_encode(
                    array_intersect_key($value, array_flip(self::VISIBLE_PAYMENT_KEYS)),
                    JSON_UNESCAPED_UNICODE,
                );

                continue;
            }

            $clean[$key] = is_scalar($value) || $value === null
                ? (string) ($value ?? '—')
                : (json_encode($value, JSON_UNESCAPED_UNICODE) ?: '—');
        }

        return $clean;
    }

    /**
     * Error del aviso, saneado y truncado: nunca se pinta la respuesta cruda del
     * banco ni una traza con credenciales.
     */
    private static function sanitizedError(WebhookCall $record): string
    {
        $error = (string) ($record->getAttribute('error') ?? '');

        if (trim($error) === '') {
            return '—';
        }

        $clean = Str::of($error)
            ->replaceMatches('/(password|secret|token|authorization|api[_-]?key)\s*[:=]\s*\S+/i', '$1: [redacted]')
            ->toString();

        return Str::limit($clean, 200);
    }
}
