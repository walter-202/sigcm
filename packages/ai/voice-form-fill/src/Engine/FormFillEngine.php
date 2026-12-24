<?php

declare(strict_types=1);

namespace Walter\VoiceFormFill\Engine;

use Walter\VoiceFormFill\Contracts\FormCatalog;
use Walter\VoiceFormFill\Contracts\LanguageModel;
use Walter\VoiceFormFill\Exceptions\EmptyTranscriptException;
use Walter\VoiceFormFill\Exceptions\ModelTranscriptionNotImplemented;
use Walter\VoiceFormFill\Protocol\FillProposal;
use Walter\VoiceFormFill\Protocol\FillRequest;
use Walter\VoiceFormFill\Protocol\FormDefinition;
use Walter\VoiceFormFill\TranscriptionMode;

final class FormFillEngine
{
    public function __construct(
        private readonly FormCatalog $catalog,
        private readonly LanguageModel $languageModel,
        private readonly ProposalSanitizer $sanitizer = new ProposalSanitizer,
    ) {}

    public function fill(FillRequest $request): FillProposal
    {
        if (trim($request->transcript) === '') {
            if ($request->transcriptionMode === TranscriptionMode::Model) {
                throw new ModelTranscriptionNotImplemented;
            }

            throw new EmptyTranscriptException;
        }

        $form = $this->resolveForm($request);
        $raw = $this->languageModel->propose($request->toArray($form));

        return $this->sanitizer->sanitize($form, $raw, $request->transcript, $request->currentValues);
    }

    private function resolveForm(FillRequest $request): FormDefinition
    {
        if ($request->form instanceof FormDefinition && $request->form->id !== '') {
            return $request->form;
        }

        return $this->catalog->get($request->formId);
    }
}
