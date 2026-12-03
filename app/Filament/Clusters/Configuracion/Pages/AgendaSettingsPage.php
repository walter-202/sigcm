<?php

declare(strict_types=1);

namespace App\Filament\Clusters\Configuracion\Pages;

use App\Filament\Clusters\Configuracion\ConfiguracionCluster;
use App\Settings\AgendaSettings;
use BackedEnum;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Pages\SettingsPage;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

/**
 * Ajustes de agenda (#35): duración, tolerancias y horario de atención.
 *
 * Reemplaza la pantalla suelta «Horario de atención»: el horario vive aquí como
 * `AgendaSettings::openings`, con la misma forma que consumía
 * `ClinicHoursProvider`.
 */
class AgendaSettingsPage extends SettingsPage
{
    protected static string $settings = AgendaSettings::class;

    protected static ?string $cluster = ConfiguracionCluster::class;

    protected static ?int $navigationSort = 1;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    public function getTitle(): string
    {
        return __('ajustes.agenda.title');
    }

    public function getSubheading(): ?string
    {
        return __('ajustes.agenda.subtitle');
    }

    public static function getNavigationLabel(): string
    {
        return __('ajustes.agenda.nav');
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
                Section::make(__('ajustes.agenda.section_rules'))
                    ->schema([
                        Select::make('slot_minutes')
                            ->label(__('ajustes.agenda.slot_minutes'))
                            ->options(fn (Get $get): array => collect($get('allowed_slot_minutes') ?? [30, 45])
                                ->mapWithKeys(fn (int $minutes): array => [$minutes => __('ajustes.agenda.minutes', ['minutes' => $minutes])])
                                ->all())
                            ->required(),
                        Select::make('allowed_slot_minutes')
                            ->label(__('ajustes.agenda.allowed_slot_minutes'))
                            ->multiple()
                            ->options(fn (): array => collect([15, 20, 30, 45, 60])
                                ->mapWithKeys(fn (int $minutes): array => [$minutes => __('ajustes.agenda.minutes', ['minutes' => $minutes])])
                                ->all())
                            ->required(),
                        TextInput::make('expiry_grace_minutes')
                            ->label(__('ajustes.agenda.expiry_grace_minutes'))
                            ->helperText(__('ajustes.agenda.expiry_grace_minutes_help'))
                            ->numeric()
                            ->minValue(0)
                            ->required(),
                        TextInput::make('min_booking_lead_minutes')
                            ->label(__('ajustes.agenda.min_booking_lead_minutes'))
                            ->numeric()
                            ->minValue(0)
                            ->required(),
                        TextInput::make('max_booking_lead_days')
                            ->label(__('ajustes.agenda.max_booking_lead_days'))
                            ->numeric()
                            ->minValue(1)
                            ->required(),
                    ])
                    ->columns(2),
                Section::make(__('ajustes.agenda.section_hours'))
                    ->description(__('ajustes.agenda.section_hours_desc'))
                    ->schema([
                        Repeater::make('openings')
                            ->hiddenLabel()
                            ->addable(false)
                            ->deletable(false)
                            ->reorderable(false)
                            ->columns(1)
                            ->itemLabel(fn (array $state): string => (string) __('sigcm.schedule.weekdays_short.'.($state['day'] ?? 1)))
                            ->schema([
                                Toggle::make('is_open')
                                    ->label(__('ajustes.agenda.is_open'))
                                    ->live(),
                                Repeater::make('ranges')
                                    ->label(__('ajustes.agenda.openings'))
                                    ->schema([
                                        TimePicker::make('opens_at')
                                            ->label(__('ajustes.agenda.opens_at'))
                                            ->seconds(false)
                                            ->required(),
                                        TimePicker::make('closes_at')
                                            ->label(__('ajustes.agenda.closes_at'))
                                            ->seconds(false)
                                            ->required(),
                                    ])
                                    ->columns(2)
                                    ->addActionLabel(__('ajustes.agenda.add_range'))
                                    ->defaultItems(1)
                                    ->visible(fn (Get $get): bool => (bool) $get('is_open')),
                            ]),
                    ]),
            ]);
    }

    /**
     * Convierte el horario guardado (7 días con tramos) en las filas del
     * formulario, y de vuelta al guardar.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var array<int, list<array{opens_at: string, closes_at: string}>> $openings */
        $openings = is_array($data['openings'] ?? null) ? $data['openings'] : [];

        $week = [];

        foreach (range(1, 7) as $day) {
            $ranges = $openings[$day] ?? $openings[(string) $day] ?? [];

            $week[] = [
                'day' => $day,
                'is_open' => $ranges !== [],
                'ranges' => $ranges !== [] ? $ranges : [['opens_at' => '08:00', 'closes_at' => '12:00']],
            ];
        }

        $data['openings'] = $week;

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $weekly = array_fill(1, 7, []);

        foreach (($data['openings'] ?? []) as $row) {
            $day = (int) ($row['day'] ?? 0);

            if ($day < 1 || $day > 7 || ! ($row['is_open'] ?? false)) {
                continue;
            }

            foreach (($row['ranges'] ?? []) as $range) {
                $opens = substr((string) ($range['opens_at'] ?? ''), 0, 5);
                $closes = substr((string) ($range['closes_at'] ?? ''), 0, 5);

                if ($opens === '' || $closes === '' || $opens >= $closes) {
                    continue;
                }

                $weekly[$day][] = ['opens_at' => $opens, 'closes_at' => $closes];
            }
        }

        $data['openings'] = $weekly;

        return $data;
    }
}
