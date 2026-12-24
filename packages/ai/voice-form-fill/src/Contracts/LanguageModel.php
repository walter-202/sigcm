<?php

declare(strict_types=1);

namespace Walter\VoiceFormFill\Contracts;

/**
 * Adaptador hacia cualquier LLM (Laravel AI, OpenRouter, Gemini, OpenAI, Ollama, mock).
 */
interface LanguageModel
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function propose(array $payload): array;
}
