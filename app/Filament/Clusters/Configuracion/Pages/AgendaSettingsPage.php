<?php

declare(strict_types=1);

namespace App\Filament\Clusters\Configuracion\Pages;

use App\Filament\Clusters\Configuracion\ConfiguracionCluster;
use App\Models\Doctor;
use App\Models\Site;
use App\Settings\AgendaSettings;
use App\Support\Appointments\DoctorSiteAssignment;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Pages\SettingsPage;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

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

    public static function canAccess(): bool
    {
        return Auth::user()?->can(ConfiguracionCluster::PERMISSION) ?? false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('ajustes.agenda.section_rules'))
                    ->columnSpanFull()
                    ->schema([
                        Select::make('slot_minutes')
                            ->label(__('ajustes.agenda.slot_minutes'))
                            ->options(fn (Get $get): array => collect($get('allowed_slot_minutes') ?? [30, 45])
                                ->mapWithKeys(fn (int $minutes): array => [$minutes => __('ajustes.minutes', ['minutes' => $minutes])])
                                ->all())
                            ->native(false)
                            ->required(),
                        Select::make('allowed_slot_minutes')
                            ->label(__('ajustes.agenda.allowed_slot_minutes'))
                            ->multiple()
                            ->options(fn (): array => collect([15, 20, 30, 45, 60])
                                ->mapWithKeys(fn (int $minutes): array => [$minutes => __('ajustes.minutes', ['minutes' => $minutes])])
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
                    ->columnSpanFull()
                    ->schema([
                        Repeater::make('openings')
                            ->hiddenLabel()
                            ->addable(false)
                            ->deletable(false)
                            ->reorderable(false)
                            ->columns(1)
                            ->itemLabel(fn (array $state): string => (string) __('sigcm.schedule.weekdays_short.'.($state['day'] ?? 1)))
                            ->schema([
                                Hidden::make('day'),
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
                Section::make(__('ajustes.agenda.doctor_windows'))
                    ->description(__('ajustes.agenda.doctor_windows_help'))
                    ->columnSpanFull()
                    ->schema([
                        Repeater::make('doctor_windows')
                            ->label(__('ajustes.agenda.doctor_windows'))
                            ->hiddenLabel()->defaultItems(0)->reorderable(false)
                            ->columns(5)->addActionLabel(__('ajustes.agenda.add_range'))
                            ->schema([
                                ...$this->scopeFields(true),
                                Select::make('weekday')
                                    ->label(__('ajustes.agenda.weekday'))
                                    ->options(__('sigcm.schedule.weekdays_short'))->required(),
                                TimePicker::make('opens_at')
                                    ->label(__('ajustes.agenda.opens_at'))->seconds(false)->required(),
                                TimePicker::make('closes_at')
                                    ->label(__('ajustes.agenda.closes_at'))->seconds(false)->required()->after('opens_at'),
                            ]),
                    ]),
                Section::make(__('ajustes.agenda.closures'))
                    ->description(__('ajustes.agenda.closures_help'))
                    ->columnSpanFull()
                    ->schema([
                        Repeater::make('closures')
                            ->label(__('ajustes.agenda.closures'))
                            ->hiddenLabel()->defaultItems(0)->reorderable(false)
                            ->columns(5)->addActionLabel(__('ajustes.agenda.add_closure'))
                            ->schema([
                                ...$this->scopeFields(false),
                                DatePicker::make('date')
                                    ->label(__('ajustes.agenda.date'))->required(),
                                TimePicker::make('opens_at')
                                    ->label(__('ajustes.agenda.from'))->seconds(false)->requiredWith('closes_at'),
                                TimePicker::make('closes_at')
                                    ->label(__('ajustes.agenda.until'))->seconds(false)->requiredWith('opens_at')->after('opens_at'),
                            ]),
                    ]),
            ]);
    }

    /** @return list<Select> */
    private function scopeFields(bool $required): array
    {
        return [
            Select::make('site_id')
                ->label(__('sedes.singular'))
                ->options(fn (): array => once(fn (): array => Site::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all()))
                ->placeholder($required ? null : __('sedes.selector.all'))
                ->live()->afterStateUpdated(fn (Set $set) => $set('doctor_id', null))
                ->required($required),
            Select::make('doctor_id')
                ->label(__('sigcm.fields.doctor'))
                ->placeholder($required ? null : __('sigcm.schedule.all_doctors'))
                ->options(function (Get $get): array {
                    $siteId = (int) $get('site_id');

                    return $siteId === 0 ? [] : once(fn (): array => DoctorSiteAssignment::options(Doctor::query(), $siteId)
                        ->orderBy('last_names')->get()->pluck('full_name', 'id')->all());
                })
                ->visible(fn (Get $get): bool => filled($get('site_id')))
                ->searchable()->required($required),
        ];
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
