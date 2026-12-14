<?php

declare(strict_types=1);

namespace App\Filament\Resources\Patients\Schemas;

use App\Enums\DocumentType;
use App\Enums\Sex;
use App\Models\Patient;
use App\Support\Patients\PatientContactRules;
use Carbon\Carbon;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Validation\Rules\Unique;
use Throwable;

class PatientForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                ...PatientDuplicateCallouts::callouts(ignoreCurrentPatient: true),

                Section::make(__('sigcm.patients.form.identification_section'))
                    ->description(__('sigcm.patients.form.identification_desc'))
                    ->columnSpanFull()
                    ->schema([
                        Grid::make(12)
                            ->schema([
                                TextInput::make('first_names')
                                    ->label(__('sigcm.fields.first_names'))
                                    ->placeholder(__('sigcm.patients.form.first_names_placeholder'))
                                    ->required()
                                    ->live(onBlur: true)
                                    ->maxLength(150)
                                    ->columnSpan(['default' => 12, 'md' => 6]),
                                TextInput::make('last_names')
                                    ->label(__('sigcm.fields.last_names'))
                                    ->placeholder(__('sigcm.patients.form.last_names_placeholder'))
                                    ->required()
                                    ->live(onBlur: true)
                                    ->maxLength(150)
                                    ->columnSpan(['default' => 12, 'md' => 6]),
                                Select::make('document_type')
                                    ->label(__('sigcm.fields.document_type'))
                                    ->options(DocumentType::class)
                                    ->required()
                                    ->live()
                                    ->columnSpan(['default' => 12, 'md' => 4]),
                                TextInput::make('document_number')
                                    ->label(__('sigcm.fields.document_number'))
                                    ->placeholder(__('sigcm.patients.form.document_number_placeholder'))
                                    ->helperText(__('sigcm.patients.form.document_helper'))
                                    ->required()
                                    ->live(onBlur: true)
                                    ->rule(fn (Get $get) => PatientContactRules::documentNumberRule(
                                        fn (): mixed => $get('document_type'),
                                    ))
                                    ->unique(
                                        ignoreRecord: true,
                                        modifyRuleUsing: fn (Unique $rule, Get $get): Unique => $rule->where('document_type', $get('document_type'))
                                    )
                                    ->maxLength(60)
                                    ->columnSpan(['default' => 12, 'md' => 4]),
                                DatePicker::make('birth_date')
                                    ->label(__('sigcm.fields.birth_date'))
                                    ->maxDate(now())
                                    ->live()
                                    ->helperText(function (?string $state): string {
                                        if (blank($state)) {
                                            return __('sigcm.patients.form.birth_date_helper');
                                        }

                                        try {
                                            $age = Carbon::parse($state)->age;

                                            return __('sigcm.patients.form.birth_date_age_helper', ['age' => $age]);
                                        } catch (Throwable) {
                                            return __('sigcm.patients.form.birth_date_helper');
                                        }
                                    })
                                    ->columnSpan(['default' => 12, 'md' => 4]),
                                Select::make('sex')
                                    ->label(__('sigcm.fields.sex'))
                                    ->options(Sex::class)
                                    ->placeholder(__('enums.sex.NO_INFORMADO'))
                                    ->columnSpan(['default' => 12, 'md' => 4]),
                            ]),
                    ]),

                Section::make(__('sigcm.patients.form.contact_section'))
                    ->description(__('sigcm.patients.form.contact_desc'))
                    ->columnSpanFull()
                    ->schema([
                        Grid::make(12)
                            ->schema([
                                TextInput::make('phone')
                                    ->label(__('sigcm.fields.phone'))
                                    ->placeholder(__('sigcm.patients.form.phone_placeholder'))
                                    ->tel()
                                    ->required()
                                    ->rule(fn (Get $get) => PatientContactRules::phoneRule(
                                        fn (): mixed => $get('document_type'),
                                    ))
                                    ->live(onBlur: true)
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
                                    ->maxLength(40)
                                    ->columnSpan(['default' => 12, 'md' => 6]),
                                TextInput::make('email')
                                    ->label(__('sigcm.fields.email'))
                                    ->placeholder(__('sigcm.patients.form.email_placeholder'))
                                    ->email()
                                    ->maxLength(255)
                                    ->columnSpan(['default' => 12, 'md' => 6]),
                                TextInput::make('address')
                                    ->label(__('sigcm.fields.address'))
                                    ->placeholder(__('sigcm.patients.form.address_placeholder'))
                                    ->maxLength(255)
                                    ->columnSpanFull(),
                            ]),
                    ]),

                Section::make(__('sigcm.patients.form.emergency_section'))
                    ->description(__('sigcm.patients.form.emergency_desc'))
                    ->columnSpanFull()
                    ->collapsed()
                    ->schema([
                        Grid::make(12)
                            ->schema([
                                TextInput::make('emergency_contact_name')
                                    ->label(__('sigcm.fields.emergency_contact_name'))
                                    ->placeholder(__('sigcm.patients.form.emergency_name_placeholder'))
                                    ->maxLength(150)
                                    ->columnSpan(['default' => 12, 'md' => 6]),
                                TextInput::make('emergency_contact_phone')
                                    ->label(__('sigcm.fields.emergency_contact_phone'))
                                    ->placeholder(__('sigcm.patients.form.emergency_phone_placeholder'))
                                    ->tel()
                                    ->maxLength(40)
                                    ->columnSpan(['default' => 12, 'md' => 6]),
                            ]),
                    ]),

                Section::make(__('sigcm.patients.form.privacy_section'))
                    ->description(__('sigcm.patients.form.privacy_desc'))
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('privacy_consent_summary')
                            ->label(__('sigcm.fields.privacy_consent_at'))
                            ->disabled()
                            ->dehydrated(false)
                            ->afterStateHydrated(function (TextInput $component, ?Patient $record): void {
                                $component->state($record === null
                                    ? __('sigcm.patients.form.consent_missing')
                                    : $record->privacy_consent_summary);
                            })
                            ->columnSpanFull(),
                    ]),

                Section::make(__('sigcm.patients.form.status_section'))
                    ->description(__('sigcm.patients.form.status_desc'))
                    ->columnSpanFull()
                    ->schema([
                        Toggle::make('is_active')
                            ->label(__('sigcm.fields.is_active'))
                            ->helperText(__('sigcm.patients.form.active_helper'))
                            ->default(true)
                            ->inline(false)
                            ->required(),
                    ]),
            ]);
    }
}
