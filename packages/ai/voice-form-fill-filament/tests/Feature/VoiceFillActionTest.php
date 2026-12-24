<?php

declare(strict_types=1);

namespace Walter\VoiceFormFill\Filament\Tests\Feature;

use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Walter\VoiceFormFill\Contracts\FormCatalog;
use Walter\VoiceFormFill\Contracts\LanguageModel;
use Walter\VoiceFormFill\Filament\Tests\Fixtures\DraftFormPage;
use Walter\VoiceFormFill\Filament\Tests\TestCase;
use Walter\VoiceFormFill\Laravel\ArrayFormCatalog;
use Walter\VoiceFormFill\Laravel\CallableLanguageModel;
use Walter\VoiceFormFill\Protocol\FormDefinition;
use Walter\VoiceFormFill\Protocol\FormField;
use Walter\VoiceFormFill\Protocol\FormFieldType;

final class VoiceFillActionTest extends TestCase
{
    #[Test]
    public function rellena_borrador_revisable_sin_autoguardar_y_filtra_campos_no_declarados(): void
    {
        $this->app->singleton(FormCatalog::class, static fn (): ArrayFormCatalog => new ArrayFormCatalog([
            new FormDefinition(
                id: 'consultation.demo',
                title: 'Consulta demo',
                fields: [
                    new FormField('first_names', 'Nombres', FormFieldType::String, required: true),
                    new FormField('chief_complaint', 'Motivo', FormFieldType::Text, required: true),
                ],
            ),
        ]));

        $this->app->singleton(LanguageModel::class, static fn (): CallableLanguageModel => new CallableLanguageModel(
            static fn (array $payload): array => [
                'fields' => [
                    ['name' => 'first_names', 'value' => 'Lucía Mendoza', 'confidence' => 0.95],
                    ['name' => 'chief_complaint', 'value' => 'Dolor abdominal leve', 'confidence' => 0.90],
                    ['name' => 'forbidden_role', 'value' => 'super_admin', 'confidence' => 1.0],
                ],
            ],
        ));

        Livewire::test(DraftFormPage::class)
            ->callAction('voiceFill', [
                'transcript' => 'Paciente Lucía Mendoza refiere dolor abdominal leve.',
            ])
            ->assertNotified()
            ->assertSet('data.first_names', 'Lucía Mendoza')
            ->assertSet('data.chief_complaint', 'Dolor abdominal leve')
            ->assertSet('saved', false);
    }
}
