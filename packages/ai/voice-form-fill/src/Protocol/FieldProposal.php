<?php

declare(strict_types=1);

namespace Walter\VoiceFormFill\Protocol;

final readonly class FieldProposal
{
    public function __construct(
        public string $name,
        public string|int|float|bool $value,
        public float $confidence = 0.5,
    ) {}

    /**
     * @return array{name: string, value: string|int|float|bool, confidence: float}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'value' => $this->value,
            'confidence' => $this->confidence,
        ];
    }
}
