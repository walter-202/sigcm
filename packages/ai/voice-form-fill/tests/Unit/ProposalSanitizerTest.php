<?php

declare(strict_types=1);

namespace Walter\VoiceFormFill\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use Walter\VoiceFormFill\Engine\ProposalSanitizer;
use Walter\VoiceFormFill\Protocol\FormDefinition;
use Walter\VoiceFormFill\Protocol\FormField;
use Walter\VoiceFormFill\Protocol\FormFieldType;
use Walter\VoiceFormFill\Tests\TestCase;

final class ProposalSanitizerTest extends TestCase
{
    #[Test]
    public function sanitiza_fechas_enums_decimales_y_descarta_campos_no_permitidos_o_sin_evidencia(): void
    {
        $form = new FormDefinition(
            id: 'patient.quick',
            title: 'Alta rápida de paciente',
            fields: [
                new FormField('first_names', 'Nombres', FormFieldType::String, required: true, maxLength: 80),
                new FormField('sex', 'Sexo', FormFieldType::Enum, enum: ['F', 'M'], enumAliases: ['F' => ['femenino', 'mujer'], 'M' => ['masculino', 'hombre']]),
                new FormField('birth_date', 'Nacimiento', FormFieldType::Date),
                new FormField('temperature', 'Temperatura', FormFieldType::Decimal),
                new FormField('document_number', 'CI', FormFieldType::String, required: true, requireTranscriptEvidence: true),
                new FormField('role', 'Rol', FormFieldType::String, fillable: false),
            ],
        );

        $transcript = 'Paciente Ana Maria, mujer, nacida el 14 de marzo de 1992, temperatura 37,5 grados.';

        $proposal = (new ProposalSanitizer(minConfidence: 0.4))->sanitize(
            form: $form,
            raw: [
                'fields' => [
                    ['name' => 'first_names', 'value' => 'Ana Maria', 'confidence' => 0.95],
                    ['name' => 'sex', 'value' => 'mujer', 'confidence' => 0.9],
                    ['name' => 'birth_date', 'value' => '14 de marzo de 1992', 'confidence' => 0.85],
                    ['name' => 'temperature', 'value' => '37,5', 'confidence' => 0.8],
                    // Alucinación de CI no mencionada en la transcripción: debe descartarse.
                    ['name' => 'document_number', 'value' => '9999999', 'confidence' => 0.9],
                    // Campo protegido fillable=false: debe descartarse.
                    ['name' => 'role', 'value' => 'super_admin', 'confidence' => 1.0],
                    // Campo inexistente: debe descartarse.
                    ['name' => 'unknown_field', 'value' => 'hack', 'confidence' => 1.0],
                ],
                'notes' => '<b>Revisar</b> documento de identidad.',
            ],
            transcript: $transcript,
        );

        self::assertTrue($proposal->reviewRequired);
        self::assertSame([
            'first_names' => 'Ana Maria',
            'sex' => 'F',
            'birth_date' => '1992-03-14',
            'temperature' => 37.5,
        ], $proposal->values());
        self::assertSame(['document_number'], $proposal->unfilled);
        self::assertSame('Revisar documento de identidad.', $proposal->notes);
    }

    #[Test]
    public function rechaza_identificadores_parciales_desbordamientos_y_datos_mal_formados(): void
    {
        $form = new FormDefinition('demo', 'Demo', [
            new FormField('document', 'Documento', required: true, requireTranscriptEvidence: true),
            new FormField('count', 'Unidades', FormFieldType::Integer),
            new FormField('flag', 'Activo', FormFieldType::Boolean),
        ]);
        $rows = [
            ['name' => 'document', 'value' => '1234'],
            ['name' => 'count', 'value' => str_repeat('9', 40)],
            ['name' => 'flag', 'value' => []],
            ['name' => ['flag'], 'value' => true],
        ];
        $sanitizer = new ProposalSanitizer;
        $proposal = $sanitizer->sanitize($form, ['fields' => $rows], 'Documento 912345.');
        self::assertSame([], $proposal->values());
        self::assertSame(['document'], $proposal->unfilled);

        $valid = $sanitizer->sanitize($form, ['fields' => $rows], 'Documento 12-34.');
        self::assertSame(['document' => '1234'], $valid->values());
        self::assertTrue($valid->reviewRequired);
    }
}
