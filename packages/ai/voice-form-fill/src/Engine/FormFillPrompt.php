<?php

declare(strict_types=1);

namespace Walter\VoiceFormFill\Engine;

/**
 * Construye las instrucciones de sistema estándar para un LLM que implemente `LanguageModel`.
 */
final class FormFillPrompt
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public static function systemInstructions(array $payload): string
    {
        $schemaJson = json_encode($payload['form'] ?? [], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $currentJson = json_encode($payload['current_values'] ?? [], JSON_UNESCAPED_UNICODE);

        return <<<PROMPT
Eres un extractor estructurado de formularios a partir de una transcripción de voz.
Reglas obligatorias:
1. Devuelve únicamente JSON con la forma {"fields":[{"name":string,"value":scalar,"confidence":number}],"notes":string}.
2. Solo propón campos declarados como fillable=true en el esquema.
3. No inventes ni deduzcas datos ausentes en la transcripción; omite cualquier campo no mencionado.
4. Usa fechas ISO YYYY-MM-DD y valores exactos de enum cuando aplique.

Esquema del formulario:
{$schemaJson}

Valores actuales del formulario:
{$currentJson}
PROMPT;
    }
}
