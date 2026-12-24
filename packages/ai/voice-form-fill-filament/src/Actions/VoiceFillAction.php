<?php

declare(strict_types=1);

namespace Walter\VoiceFormFill\Filament\Actions;

use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Throwable;
use Walter\VoiceFormFill\Engine\FormFillEngine;
use Walter\VoiceFormFill\Protocol\FillProposal;
use Walter\VoiceFormFill\Protocol\FillRequest;
use Walter\VoiceFormFill\Protocol\FormDefinition;

/**
 * Acción Filament 5 para rellenar formularios mediante dictado por voz.
 *
 * Nunca persiste ni auto-guarda registros: solo hidrata el borrador del
 * formulario activo para revisión humana explícita.
 */
final class VoiceFillAction
{
    /**
     * @param  (Closure(FillProposal, object): void)|null  $applyProposal
     * @param  (Closure(object): array<string, mixed>)|null  $currentValuesResolver
     */
    public static function make(
        string $formId,
        ?FormDefinition $form = null,
        ?Closure $applyProposal = null,
        ?Closure $currentValuesResolver = null,
        string $name = 'voiceFill',
    ): Action {
        return Action::make($name)
            ->label(__('voice-form-fill-filament::messages.action_label'))
            ->icon(Heroicon::OutlinedMicrophone)
            ->color('gray')
            ->modalHeading(__('voice-form-fill-filament::messages.modal_heading'))
            ->modalDescription(__('voice-form-fill-filament::messages.modal_description'))
            ->modalSubmitActionLabel(__('voice-form-fill-filament::messages.modal_submit'))
            ->schema([
                Textarea::make('transcript')
                    ->label(__('voice-form-fill-filament::messages.transcript_label'))
                    ->placeholder(__('voice-form-fill-filament::messages.transcript_placeholder'))
                    ->rows(5)
                    ->required(),
            ])
            ->action(static function (array $data, object $livewire) use ($formId, $form, $applyProposal, $currentValuesResolver): void {
                $transcript = trim((string) ($data['transcript'] ?? ''));

                $currentValues = $currentValuesResolver !== null
                    ? $currentValuesResolver($livewire)
                    : self::extractFormState($livewire);

                try {
                    $proposal = app(FormFillEngine::class)->fill(new FillRequest(
                        formId: $formId,
                        transcript: $transcript,
                        currentValues: $currentValues,
                        form: $form,
                        locale: (string) config('voice-form-fill.default_locale', 'es-BO'),
                    ));
                } catch (Throwable $exception) {
                    Notification::make()
                        ->title(__('voice-form-fill-filament::messages.failed'))
                        ->body($exception->getMessage())
                        ->danger()
                        ->send();

                    return;
                }

                $values = $proposal->values();

                if ($values === []) {
                    Notification::make()
                        ->title(__('voice-form-fill-filament::messages.no_fields_extracted'))
                        ->warning()
                        ->send();

                    return;
                }

                if ($applyProposal !== null) {
                    $applyProposal($proposal, $livewire);
                } else {
                    self::applyToLivewireForm($livewire, array_merge($currentValues, $values));
                }

                $body = $proposal->unfilled !== []
                    ? (string) __('voice-form-fill-filament::messages.missing_required', [
                        'fields' => implode(', ', $proposal->unfilled),
                    ])
                    : ($proposal->notes !== '' ? $proposal->notes : null);

                Notification::make()
                    ->title(__('voice-form-fill-filament::messages.draft_applied', ['count' => count($values)]))
                    ->body($body)
                    ->success()
                    ->send();
            });
    }

    /**
     * @return array<string, mixed>
     */
    private static function extractFormState(object $livewire): array
    {
        if (property_exists($livewire, 'data') && is_array($livewire->data)) {
            /** @var array<string, mixed> $state */
            $state = $livewire->data;

            return $state;
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $mergedState
     */
    private static function applyToLivewireForm(object $livewire, array $mergedState): void
    {
        if (property_exists($livewire, 'data') && is_array($livewire->data)) {
            $livewire->data = $mergedState;
        }
    }
}
