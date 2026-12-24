<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Error operativo o de validación al comunicarse con SIAT Bolivia.
 */
final class SiatException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        string $message,
        private readonly array $context = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * @return array<string, mixed>
     */
    public function context(): array
    {
        return $this->context;
    }
}
