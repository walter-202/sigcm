<?php

declare(strict_types=1);

namespace App\Support\Clinical;

use App\Actions\Clinical\RegistrarConsentimiento;
use App\Models\ClinicalDocument;
use App\Models\ClinicalOrder;
use App\Models\ConsentTemplate;
use App\Models\MedicalConsultation;
use App\Models\Patient;
use App\Models\User;
use App\Policies\PatientConsentPolicy;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

final class ConsentActions
{
    public static function make(Patient|MedicalConsultation $record): ActionGroup
    {
        $visit = $record instanceof MedicalConsultation ? $record : null;
        $patient = $record instanceof Patient ? $record : $record->patient;
        // Una decisión por cabecera. Cada operación vuelve a autorizar en el servidor.
        $actor = Auth::user();
        $allowed = $actor instanceof User && app(PatientConsentPolicy::class)->record($actor, $patient, $visit);

        return ActionGroup::make([
            Action::make('prepareConsent')->label(__('consent_ui.print'))->icon(Heroicon::OutlinedPrinter)
                ->visible($allowed)->schema(fn (): array => self::context($visit))
                ->action(fn (array $data): RedirectResponse => redirect()->route('sigcm.print.consent', [
                    'patient' => $patient, 'template' => $data['consent_template_id'],
                    'visit' => $visit?->id, 'order' => $data['clinical_order_id'] ?? null,
                ])),
            Action::make('recordConsent')->label(__('consent_ui.register'))->icon(Heroicon::OutlinedPencilSquare)
                ->visible($allowed)->modalDescription(__('consent_ui.explain'))
                ->schema(fn (): array => [
                    ...self::context($visit),
                    Select::make('signer')->label(__('consent_ui.signer'))->required()->live()
                        ->options(__('consents.signers')),
                    TextInput::make('representative_name')->label(__('consent_ui.name'))->maxLength(160)
                        ->visible(fn (Get $get): bool => $get('signer') === 'representante')->required(),
                    TextInput::make('representative_document')->label(__('consent_ui.document'))->maxLength(80)
                        ->visible(fn (Get $get): bool => $get('signer') === 'representante')->required(),
                    TextInput::make('relationship')->label(__('consent_ui.relationship'))->maxLength(80)
                        ->visible(fn (Get $get): bool => $get('signer') === 'representante')->required(),
                    DateTimePicker::make('signed_at')->label(__('consent_ui.date'))->required()->seconds(false)
                        ->timezone('America/La_Paz')->maxDate(fn () => now()),
                    Select::make('clinical_document_id')->label(__('consent_ui.scan'))
                        ->visible(fn (): bool => Auth::user()?->can('viewAny', ClinicalDocument::class) ?? false)
                        ->options(fn (): array => $patient->documents()->where('document_type', 'consentimiento_informado')
                            ->where(fn (Builder $q) => $q->whereNull('consultation_id')->orWhere('consultation_id', $visit?->id))
                            ->latest('id')->get()->mapWithKeys(fn (ClinicalDocument $doc): array => [
                                $doc->id => '#'.$doc->id.' · '.$doc->uploaded_at?->format('d/m/Y H:i'),
                            ])->all()),
                    Checkbox::make('paper_signed')->label(__('consent_ui.signed'))->accepted()->required(),
                ])->action(function (array $data, Schema $schema) use ($patient, $visit): void {
                    try {
                        app(RegistrarConsentimiento::class)->handle(Auth::user(), $patient, $data, $visit);
                    } catch (ValidationException $error) {
                        $messages = [];
                        foreach ($error->errors() as $field => $errors) {
                            $messages[$schema->getStatePath().'.'.$field] = $errors;
                        }

                        throw ValidationException::withMessages($messages);
                    }
                    Notification::make()->success()->title(__('consent_ui.recorded'))->send();
                }),
        ])->button()->label(__('consent_ui.clinical'))->icon(Heroicon::OutlinedDocumentCheck)->color('gray');
    }

    /** @return list<Select> */
    private static function context(?MedicalConsultation $visit): array
    {
        return [
            Select::make('consent_template_id')->label(__('consent_ui.template'))->required()
                ->placeholder(__('consent_ui.template'))
                ->helperText(fn (): ?string => ConsentTemplate::where('is_active', true)->exists() ? null : __('consent_ui.missing'))
                ->options(fn (): array => ConsentTemplate::where('is_active', true)->orderBy('code')->orderByDesc('version')
                    ->get(['id', 'title', 'code', 'version', 'consent_type'])
                    ->mapWithKeys(fn (ConsentTemplate $t): array => [
                        $t->id => "v$t->version · $t->code · ".__('consents.types.'.$t->consent_type)." · $t->title",
                    ])->all()),
            Select::make('clinical_order_id')->label(__('consent_ui.order'))->helperText(__('consent_ui.order_help'))
                ->visible($visit !== null)
                ->options(fn (): array => $visit?->clinicalOrders()->where('status', 'ordered')->latest('id')->get()
                    ->mapWithKeys(fn (ClinicalOrder $o): array => [$o->id => "ORD-#$o->id · $o->title"])->all() ?? []),
        ];
    }
}
