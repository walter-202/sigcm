<?php

declare(strict_types=1);

namespace Walter\VoiceFormFill\Laravel;

use Walter\VoiceFormFill\Contracts\FormCatalog;
use Walter\VoiceFormFill\Exceptions\UnknownFormException;
use Walter\VoiceFormFill\Protocol\FormDefinition;

final class ArrayFormCatalog implements FormCatalog
{
    /**
     * @var array<string, FormDefinition>
     */
    private array $forms = [];

    /**
     * @param  list<FormDefinition>  $forms
     */
    public function __construct(array $forms = [])
    {
        foreach ($forms as $form) {
            $this->register($form);
        }
    }

    public function register(FormDefinition $form): self
    {
        $this->forms[$form->id] = $form;

        return $this;
    }

    public function get(string $formId): FormDefinition
    {
        if (! isset($this->forms[$formId])) {
            throw new UnknownFormException($formId);
        }

        return $this->forms[$formId];
    }

    public function has(string $formId): bool
    {
        return isset($this->forms[$formId]);
    }
}
