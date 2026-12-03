<?php

declare(strict_types=1);

namespace Walter\Cobros\Contracts;

/**
 * Resultado de `Gateway::healthCheck()`: sin excepciones y sin secretos.
 */
final readonly class HealthCheckResult
{
    /**
     * @param  list<string>  $details  Mensajes cortos, nunca credenciales.
     */
    public function __construct(
        public bool $ok,
        public string $message,
        public array $details = [],
    ) {}

    /**
     * @param  list<string>  $details
     */
    public static function ok(string $message = 'Conexión correcta', array $details = []): self
    {
        return new self(true, $message, $details);
    }

    /**
     * @param  list<string>  $details
     */
    public static function fail(string $message, array $details = []): self
    {
        return new self(false, $message, $details);
    }
}
