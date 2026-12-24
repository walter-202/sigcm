<?php

declare(strict_types=1);

namespace Walter\VoiceFormFill\Filament\Tests\Fixtures;

use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Walter\VoiceFormFill\Filament\Actions\VoiceFillAction;

/**
 * @property-read Schema $form
 */
final class DraftFormPage extends Page
{
    protected string $view = 'draft-form';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public bool $saved = false;

    public function mount(): void
    {
        $this->form->fill([
            'first_names' => '',
            'chief_complaint' => '',
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('first_names'),
                Textarea::make('chief_complaint'),
            ])
            ->statePath('data');
    }

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            VoiceFillAction::make('consultation.demo'),
        ];
    }
}
