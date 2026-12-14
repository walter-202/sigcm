<?php

declare(strict_types=1);

namespace App\Filament\Resources\Patients\Schemas;

use App\Enums\DocumentType;
use App\Filament\Resources\Patients\PatientResource;
use App\Models\Patient;
use App\Queries\PacienteDuplicadoQuery;
use App\Support\Patients\PatientContactRules;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;

/**
 * Componentes reutilizables para avisos de duplicados y modal de alta rápida (#20).
 */
final class PatientDuplicateCallouts
{
    /**
     * @return list<Component>
     */
    public static function callouts(bool $ignoreCurrentPatient = false): array
    {
        return [
            Callout::make(__('sigcm.patients.duplicates.document_block_heading'))
                ->danger()
                ->icon(Heroicon::OutlinedNoSymbol)
                ->columnSpanFull()
                ->visible(fn (Get $get, mixed $record): bool => self::documentMatch(
                    $get,
                    $ignoreCurrentPatient && $record instanceof Patient ? (int) $record->getKey() : null,
                ) instanceof Patient)
                ->description(function (Get $get, mixed $record) use ($ignoreCurrentPatient): ?string {
                    $existing = self::documentMatch(
                        $get,
                        $ignoreCurrentPatient && $record instanceof Patient ? (int) $record->getKey() : null,
                    );

                    if (! $existing instanceof Patient) {
                        return null;
                    }

                    return __('sigcm.patients.duplicates.document_block_body', [
                        'name' => $existing->full_name,
                        'doc' => trim(($existing->document_type ?? '').' '.($existing->document_number ?? '')),
                    ]);
                })
                ->actions([
                    function (Get $get, mixed $record) use ($ignoreCurrentPatient): array {
                        $existing = self::documentMatch(
                            $get,
                            $ignoreCurrentPatient && $record instanceof Patient ? (int) $record->getKey() : null,
                        );

                        if (! $existing instanceof Patient) {
                            return [];
                        }

                        return [self::viewPatientAction($existing, 'abrirDuplicadoDocumento')];
                    },
                ]),

            Callout::make(__('sigcm.patients.duplicates.possible_heading'))
                ->warning()
                ->icon(Heroicon::OutlinedExclamationTriangle)
                ->columnSpanFull()
                ->visible(function (Get $get, mixed $record) use ($ignoreCurrentPatient): bool {
                    $ignoreId = $ignoreCurrentPatient && $record instanceof Patient ? (int) $record->getKey() : null;

                    if (self::documentMatch($get, $ignoreId) instanceof Patient) {
                        return false;
                    }

                    return self::possibleMatches($get, $ignoreId) !== [];
                })
                ->description(function (Get $get, mixed $record) use ($ignoreCurrentPatient): ?string {
                    $ignoreId = $ignoreCurrentPatient && $record instanceof Patient ? (int) $record->getKey() : null;
                    $matches = self::possibleMatches($get, $ignoreId);

                    if ($matches === []) {
                        return null;
                    }

                    $details = collect($matches)
                        ->map(fn (array $match): string => $match['patient']->full_name.' ('.implode(', ', $match['reasons']).')')
                        ->implode(' · ');

                    return __('sigcm.patients.duplicates.possible_body', ['details' => $details]);
                })
                ->actions([
                    function (Get $get, mixed $record) use ($ignoreCurrentPatient): array {
                        $ignoreId = $ignoreCurrentPatient && $record instanceof Patient ? (int) $record->getKey() : null;

                        return collect(self::possibleMatches($get, $ignoreId))
                            ->values()
                            ->map(fn (array $match, int $index): Action => self::viewPatientAction(
                                $match['patient'],
                                "abrirPosibleDuplicado{$index}",
                            ))
                            ->all();
                    },
                ]),
        ];
    }

    /**
     * Campos D8 esenciales para alta rápida de paciente desde el selector de citas (#20).
     *
     * @return list<Component>
     */
    public static function quickCreateSchema(): array
    {
        return [
            ...self::callouts(ignoreCurrentPatient: false),
            Grid::make(['default' => 1, 'md' => 2])
                ->schema([
                    Select::make('document_type')
                        ->label(__('sigcm.fields.document_type'))
                        ->options(DocumentType::class)
                        ->default(DocumentType::Ci->value)
                        ->native(false)
                        ->required()
                        ->live(),
                    TextInput::make('document_number')
                        ->label(__('sigcm.fields.document_number'))
                        ->placeholder(__('sigcm.patients.form.document_number_placeholder'))
                        ->helperText(__('sigcm.patients.form.document_helper'))
                        ->required()
                        ->live(onBlur: true)
                        ->rule(fn (Get $get) => PatientContactRules::documentNumberRule(
                            fn (): mixed => $get('document_type'),
                        ))
                        ->rule(fn (Get $get): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                            $type = $get('document_type');
                            $existing = app(PacienteDuplicadoQuery::class)->findByDocument(
                                $type instanceof DocumentType ? $type : (is_string($type) ? $type : null),
                                is_string($value) ? $value : null,
                            );

                            if ($existing instanceof Patient) {
                                $fail(__('sigcm.patients.duplicates.document_exists', [
                                    'name' => $existing->full_name,
                                ]));
                            }
                        })
                        ->maxLength(60),
                    TextInput::make('first_names')
                        ->label(__('sigcm.fields.first_names'))
                        ->placeholder(__('sigcm.patients.form.first_names_placeholder'))
                        ->required()
                        ->live(onBlur: true)
                        ->maxLength(150),
                    TextInput::make('last_names')
                        ->label(__('sigcm.fields.last_names'))
                        ->placeholder(__('sigcm.patients.form.last_names_placeholder'))
                        ->required()
                        ->live(onBlur: true)
                        ->maxLength(150),
                    TextInput::make('phone')
                        ->label(__('sigcm.fields.phone'))
                        ->placeholder(__('sigcm.patients.form.phone_placeholder'))
                        ->tel()
                        ->required()
                        ->live(onBlur: true)
                        ->rule(fn (Get $get) => PatientContactRules::phoneRule(
                            fn (): mixed => $get('document_type'),
                        ))
                        ->afterStateUpdated(function (?string $state, Get $get, callable $set): void {
                            $type = $get('document_type');
                            $normalized = PatientContactRules::normalizePhone(
                                $state,
                                $type instanceof DocumentType ? $type : DocumentType::tryFrom((string) $type),
                            );

                            if ($normalized !== null) {
                                $set('phone', $normalized);
                            }
                        })
                        ->helperText(fn (Get $get): string => PatientContactRules::phoneHelper(
                            $get('document_type') instanceof DocumentType
                                ? $get('document_type')
                                : DocumentType::tryFrom((string) $get('document_type')),
                        ))
                        ->maxLength(40),
                    DatePicker::make('birth_date')
                        ->label(__('sigcm.fields.birth_date'))
                        ->maxDate(now())
                        ->live()
                        ->helperText(__('sigcm.patients.form.birth_date_helper')),
                ]),
        ];
    }

    private static function documentMatch(Get $get, ?int $ignorePatientId): ?Patient
    {
        $type = $get('document_type');
        $number = $get('document_number');

        return app(PacienteDuplicadoQuery::class)->findByDocument(
            $type instanceof DocumentType ? $type : (is_string($type) ? $type : null),
            is_string($number) ? $number : null,
            $ignorePatientId,
        );
    }

    /**
     * @return list<array{patient: Patient, reasons: list<string>}>
     */
    private static function possibleMatches(Get $get, ?int $ignorePatientId): array
    {
        $type = $get('document_type');
        $first = $get('first_names');
        $last = $get('last_names');
        $phone = $get('phone');

        return app(PacienteDuplicadoQuery::class)->findPossibleDuplicateMatches(
            firstNames: is_string($first) ? $first : null,
            lastNames: is_string($last) ? $last : null,
            birthDate: $get('birth_date'),
            phone: is_string($phone) ? $phone : null,
            documentType: $type instanceof DocumentType ? $type : (is_string($type) ? $type : null),
            ignorePatientId: $ignorePatientId,
        );
    }

    private static function viewPatientAction(Patient $patient, string $name): Action
    {
        return Action::make($name)
            ->label(__('sigcm.patients.duplicates.view_existing', ['name' => $patient->full_name]))
            ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
            ->url(PatientResource::getUrl('view', ['record' => $patient]))
            ->openUrlInNewTab();
    }
}
