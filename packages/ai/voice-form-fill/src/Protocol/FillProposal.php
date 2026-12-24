<?php

declare(strict_types=1);

namespace Walter\VoiceFormFill\Protocol;

/**
 * Propuesta sanitizada para rellenar el formulario como borrador revisable (nunca auto-guarda).
 */
final readonly class FillProposal
{
    /**
     * @param  list<FieldProposal>  $fields
     * @param  list<string>  $unfilled
     */
    public function __construct(
        public string $formId,
        public array $fields,
        public array $unfilled = [],
        public string $notes = '',
        public bool $reviewRequired = true,
    ) {}

    /**
     * Mapa listo para hidratar campos de Livewire / Filament (`$set` o `$form->fill(...)`).
     *
     * @return array<string, string|int|float|bool>
     */
    public function values(): array
    {
        $map = [];

        foreach ($this->fields as $field) {
            $map[$field->name] = $field->value;
        }

        return $map;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'form_id' => $this->formId,
            'fields' => array_map(static fn (FieldProposal $field): array => $field->toArray(), $this->fields),
            'unfilled' => $this->unfilled,
            'notes' => $this->notes,
            'review_required' => $this->reviewRequired,
        ];
    }
}
