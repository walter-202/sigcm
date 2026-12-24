<?php

declare(strict_types=1);

namespace Walter\WhatsApp\Data;

/**
 * Credenciales de WhatsApp Cloud API para una sede/tenant.
 */
final readonly class WhatsAppCredentials
{
    public function __construct(
        public string $token,
        public string $phoneNumberId,
        public string $graphBaseUrl,
        public string $graphVersion,
        public ?string $defaultTemplateName = null,
        public string $defaultTemplateLanguage = 'es',
    ) {}

    public static function defaultGraphBaseUrl(): string
    {
        return rtrim((string) config('whatsapp.graph_base_url', 'https://graph.facebook.com'), '/');
    }

    public static function defaultGraphVersion(): string
    {
        return ltrim((string) config('whatsapp.graph_version', 'v21.0'), 'v');
    }

    public static function empty(): self
    {
        return new self(
            token: '',
            phoneNumberId: '',
            graphBaseUrl: self::defaultGraphBaseUrl(),
            graphVersion: self::defaultGraphVersion(),
        );
    }

    public static function fromEnv(): self
    {
        $template = trim((string) config('whatsapp.fallback.template_name', ''));

        return new self(
            token: trim((string) config('whatsapp.fallback.token', '')),
            phoneNumberId: trim((string) config('whatsapp.fallback.phone_number_id', '')),
            graphBaseUrl: self::defaultGraphBaseUrl(),
            graphVersion: self::defaultGraphVersion(),
            defaultTemplateName: $template !== '' ? $template : null,
            defaultTemplateLanguage: trim((string) config('whatsapp.fallback.template_language', 'es')) ?: 'es',
        );
    }

    public function isComplete(): bool
    {
        return $this->token !== '' && $this->phoneNumberId !== '';
    }

    public function messagesUrl(): string
    {
        return rtrim($this->graphBaseUrl, '/').'/v'.ltrim($this->graphVersion, 'v').'/'.$this->phoneNumberId.'/messages';
    }
}
