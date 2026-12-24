<?php

declare(strict_types=1);

namespace Walter\VoiceFormFill\Protocol;

/**
 * Contrato de formulario que declara exactamente qué campos puede proponer el modelo.
 */
final readonly class FormDefinition
{
    /**
     * @param  list<FormField>  $fields
     */
    public function __construct(
        public string $id,
        public string $title,
        public array $fields,
        public ?string $instructions = null,
    ) {}

    public function field(string $name): ?FormField
    {
        foreach ($this->fields as $field) {
            if ($field->name === $name) {
                return $field;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public function requiredNames(): array
    {
        $names = [];

        foreach ($this->fields as $field) {
            if ($field->required && $field->fillable) {
                $names[] = $field->name;
            }
        }

        return $names;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'instructions' => $this->instructions,
            'fields' => array_map(static fn (FormField $field): array => $field->toArray(), $this->fields),
        ];
    }
}
