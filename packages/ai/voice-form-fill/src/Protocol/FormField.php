<?php

declare(strict_types=1);

namespace Walter\VoiceFormFill\Protocol;

/**
 * Definición tipada de un campo rellenable por voz.
 */
final readonly class FormField
{
    /**
     * @param  list<string>|null  $enum
     * @param  array<string, list<string>>|null  $enumAliases
     */
    public function __construct(
        public string $name,
        public string $label,
        public FormFieldType $type = FormFieldType::String,
        public bool $required = false,
        public bool $fillable = true,
        public ?int $maxLength = null,
        public ?array $enum = null,
        public ?array $enumAliases = null,
        public bool $requireTranscriptEvidence = false,
        public ?string $hint = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'name' => $this->name,
            'label' => $this->label,
            'type' => $this->type->value,
            'required' => $this->required,
            'fillable' => $this->fillable,
            'max_length' => $this->maxLength,
            'enum' => $this->enum,
            'hint' => $this->hint,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
