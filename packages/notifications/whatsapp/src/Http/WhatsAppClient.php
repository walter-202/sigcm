<?php

declare(strict_types=1);

namespace Walter\WhatsApp\Http;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Walter\WhatsApp\Data\WhatsAppCredentials;
use Walter\WhatsApp\Data\WhatsAppMessage;
use Walter\WhatsApp\Data\WhatsAppSendResult;
use Walter\WhatsApp\Exceptions\WhatsAppException;
use Walter\WhatsApp\Support\PhoneNormalizer;

/**
 * Cliente HTTP de WhatsApp Cloud API (Meta Graph API).
 */
final class WhatsAppClient
{
    public function send(WhatsAppCredentials $credentials, WhatsAppMessage $message): WhatsAppSendResult
    {
        if (! $credentials->isComplete()) {
            throw new WhatsAppException((string) __('whatsapp::messages.errors.incomplete_credentials'));
        }

        $recipient = PhoneNormalizer::normalize($message->to);

        if ($recipient === null) {
            throw new WhatsAppException((string) __('whatsapp::messages.errors.invalid_recipient'));
        }

        if (! $message->usesTemplate() && trim($message->body) === '') {
            throw new WhatsAppException((string) __('whatsapp::messages.errors.empty_body'));
        }

        $timeout = max(1, (int) config('whatsapp.http.timeout', 8));
        $connectTimeout = max(1, (int) config('whatsapp.http.connect_timeout', 3));

        try {
            $response = Http::withToken($credentials->token)
                ->acceptJson()
                ->asJson()
                ->timeout($timeout)
                ->connectTimeout($connectTimeout)
                ->post($credentials->messagesUrl(), $this->buildPayload($recipient, $message));
        } catch (ConnectionException $exception) {
            throw new WhatsAppException(
                (string) __('whatsapp::messages.errors.connection_error', ['message' => $exception->getMessage()]),
                ['recipient' => $recipient],
                $exception,
            );
        }

        if (! $response->successful()) {
            throw new WhatsAppException(
                (string) __('whatsapp::messages.errors.http_error', ['status' => $response->status()]),
                ['status' => $response->status(), 'recipient' => $recipient],
            );
        }

        /** @var mixed $messageId */
        $messageId = $response->json('messages.0.id');

        if (! is_string($messageId) || trim($messageId) === '') {
            throw new WhatsAppException((string) __('whatsapp::messages.errors.missing_message_id'));
        }

        return new WhatsAppSendResult(
            messageId: $messageId,
            recipient: $recipient,
            httpStatus: $response->status(),
            usedTemplate: $message->usesTemplate(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPayload(string $recipient, WhatsAppMessage $message): array
    {
        $base = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $recipient,
        ];

        if (! $message->usesTemplate()) {
            return array_merge($base, [
                'type' => 'text',
                'text' => [
                    'preview_url' => false,
                    'body' => $message->body,
                ],
            ]);
        }

        $parameters = array_map(
            static fn (string $text): array => ['type' => 'text', 'text' => $text],
            $message->templateParameters,
        );

        $template = [
            'name' => $message->templateName,
            'language' => ['code' => $message->templateLanguage],
        ];

        if ($parameters !== []) {
            $template['components'] = [
                [
                    'type' => 'body',
                    'parameters' => $parameters,
                ],
            ];
        }

        return array_merge($base, [
            'type' => 'template',
            'template' => $template,
        ]);
    }
}
