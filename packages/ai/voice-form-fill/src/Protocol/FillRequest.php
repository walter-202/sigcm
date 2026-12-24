<?php

declare(strict_types=1);

namespace Walter\VoiceFormFill\Protocol;

use Walter\VoiceFormFill\TranscriptionMode;

final readonly class FillRequest
{
    /**
     * @param  array<string, mixed>  $currentValues
     */
    public function __construct(
        public string $formId,
        public string $transcript,
        public array $currentValues = [],
        public ?FormDefinition $form = null,
        public string $locale = 'es-BO',
        public TranscriptionMode $transcriptionMode = TranscriptionMode::Browser,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(FormDefinition $resolvedForm): array
    {
        return [
            'form' => $resolvedForm->toArray(),
            'transcript' => $this->transcript,
            'current_values' => $this->currentValues,
            'locale' => $this->locale,
            'transcription_mode' => $this->transcriptionMode->value,
        ];
    }
}
