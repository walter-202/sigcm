<?php

declare(strict_types=1);

namespace App\Filament\Clusters\Configuracion\Pages;

use App\Filament\Clusters\Configuracion\ConfiguracionCluster;
use App\Settings\PatientSettings;
use BackedEnum;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Toggle;
use Filament\Pages\SettingsPage;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

/**
 * Reglas de registro de pacientes (#35).
 */
class PatientSettingsPage extends SettingsPage
{
    protected static string $settings = PatientSettings::class;

    protected static ?string $cluster = ConfiguracionCluster::class;

    protected static ?int $navigationSort = 5;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedIdentification;

    public function getTitle(): string
    {
        return __('ajustes.patients.title');
    }

    public function getSubheading(): ?string
    {
        return __('ajustes.patients.subtitle');
    }

    public static function getNavigationLabel(): string
    {
        return __('ajustes.patients.nav');
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return ConfiguracionCluster::getNavigationGroup();
    }

    public static function canAccess(): bool
    {
        return Auth::user()?->can(ConfiguracionCluster::PERMISSION) ?? false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('ajustes.patients.section'))
                    ->schema([
                        CheckboxList::make('document_types')
                            ->label(__('ajustes.patients.document_types'))
                            ->options([
                                'CI' => 'CI',
                                'DNI' => 'DNI',
                                'PASAPORTE' => __('ajustes.patients.passport'),
                                'CE' => __('ajustes.patients.foreign_id'),
                                'SIM' => 'SIM',
                            ])
                            ->columns(3)
                            ->required(),
                        Toggle::make('require_document')
                            ->label(__('ajustes.patients.require_document')),
                    ]),
            ]);
    }
}
