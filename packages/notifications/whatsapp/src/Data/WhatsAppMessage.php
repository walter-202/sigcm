<?php

declare(strict_types=1);

namespace Walter\WhatsApp\Data;

/**
 * Mensaje saliente de WhatsApp (texto libre o plantilla aprobada en Meta).
 */
final readonly class WhatsAppMessage
{
    /**
     * @param  list<string>  $templateParameters
     */
    public function __construct(
        public string $to,
        public string $body = '',
        public ?string $templateName = null,
        public string $templateLanguage = 'es',
        public array $templateParameters = [],
        public ?int $tenantId = null,
    ) {}

    public static function text(string $to, string $body, ?int $tenantId = null): self
    {
        return new self(
            to: $to,
            body: $body,
            tenantId: $tenantId,
        );
    }

    /**
     * @param  list<string>  $parameters
     */
    public static function template(
        string $to,
        string $templateName,
        array $parameters = [],
        string $language = 'es',
        ?int $tenantId = null,
    ): self {
        return new self(
            to: $to,
            templateName: $templateName,
            templateLanguage: $language,
            templateParameters: array_values($parameters),
            tenantId: $tenantId,
        );
    }

    public function forTenant(?int $tenantId): self
    {
        return new self(
            to: $this->to,
            body: $this->body,
            templateName: $this->templateName,
            templateLanguage: $this->templateLanguage,
            templateParameters: $this->templateParameters,
            tenantId: $tenantId,
        );
    }

    public function usesTemplate(): bool
    {
        return $this->templateName !== null && trim($this->templateName) !== '';
    }
}
