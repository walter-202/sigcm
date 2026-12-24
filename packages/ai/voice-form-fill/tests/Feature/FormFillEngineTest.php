<?php

declare(strict_types=1);

namespace Walter\VoiceFormFill\Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use Walter\VoiceFormFill\Engine\FormFillEngine;
use Walter\VoiceFormFill\Engine\FormFillPrompt;
use Walter\VoiceFormFill\Exceptions\EmptyTranscriptException;
use Walter\VoiceFormFill\Exceptions\ModelTranscriptionNotImplemented;
use Walter\VoiceFormFill\Exceptions\UnknownFormException;
use Walter\VoiceFormFill\Laravel\ArrayFormCatalog;
use Walter\VoiceFormFill\Laravel\CallableLanguageModel;
use Walter\VoiceFormFill\Protocol\FillRequest;
use Walter\VoiceFormFill\Protocol\FormDefinition;
use Walter\VoiceFormFill\Protocol\FormField;
use Walter\VoiceFormFill\Protocol\FormFieldType;
use Walter\VoiceFormFill\Tests\TestCase;
use Walter\VoiceFormFill\TranscriptionMode;

final class FormFillEngineTest extends TestCase
{
    #[Test]
    public function ejecuta_flujo_completo_con_catalogo_y_modelo_inyectado(): void
    {
        $catalog = new ArrayFormCatalog([
            new FormDefinition(
                id: 'consultation.soap',
                title: 'Consulta médica SOAP',
                fields: [
                    new FormField('chief_complaint', 'Motivo de consulta', FormFieldType::Text, required: true),
                    new FormField('heart_rate', 'Frecuencia cardíaca', FormFieldType::Integer),
                ],
            ),
        ]);

        $capturedPrompt = '';
        $model = new CallableLanguageModel(static function (array $payload) use (&$capturedPrompt): array {
            $capturedPrompt = FormFillPrompt::systemInstructions($payload);

            return [
                'fields' => [
                    ['name' => 'chief_complaint', 'value' => 'Cefalea intensa desde ayer', 'confidence' => 0.92],
                    ['name' => 'heart_rate', 'value' => '84', 'confidence' => 0.88],
                ],
            ];
        });

        $engine = new FormFillEngine($catalog, $model);
        $proposal = $engine->fill(new FillRequest(
            formId: 'consultation.soap',
            transcript: 'Paciente refiere cefalea intensa desde ayer, frecuencia cardiaca 84.',
        ));

        self::assertStringContainsString('consultation.soap', $capturedPrompt);
        self::assertSame([
            'chief_complaint' => 'Cefalea intensa desde ayer',
            'heart_rate' => 84,
        ], $proposal->values());
        self::assertSame([], $proposal->unfilled);
        self::assertTrue($proposal->reviewRequired);
    }

    #[Test]
    public function lanza_excepciones_esperadas_para_transcripcion_vacia_modo_modelo_o_formulario_desconocido(): void
    {
        $engine = new FormFillEngine(
            new ArrayFormCatalog,
            new CallableLanguageModel(static fn (array $payload): array => []),
        );

        try {
            $engine->fill(new FillRequest('any', '   '));
            self::fail('Debió lanzar EmptyTranscriptException.');
        } catch (EmptyTranscriptException $e) {
            self::assertStringContainsString('vacía', $e->getMessage());
        }

        try {
            $engine->fill(new FillRequest('any', '', transcriptionMode: TranscriptionMode::Model));
            self::fail('Debió lanzar ModelTranscriptionNotImplemented.');
        } catch (ModelTranscriptionNotImplemented $e) {
            self::assertStringContainsString('navegador', $e->getMessage());
        }

        $this->expectException(UnknownFormException::class);
        $engine->fill(new FillRequest('no.existe', 'Dictado de prueba'));
    }
}
