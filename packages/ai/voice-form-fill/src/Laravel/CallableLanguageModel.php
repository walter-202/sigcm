<?php

declare(strict_types=1);

namespace Walter\VoiceFormFill\Laravel;

use Closure;
use Walter\VoiceFormFill\Contracts\LanguageModel;

final class CallableLanguageModel implements LanguageModel
{
    /**
     * @param  Closure(array<string, mixed>): array<string, mixed>  $handler
     */
    public function __construct(private readonly Closure $handler) {}

    public function propose(array $payload): array
    {
        return ($this->handler)($payload);
    }
}
