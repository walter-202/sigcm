<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Enums\NavigationGroup;
use App\Settings\ClinicScheduleSettings;
use App\Settings\ClinicScheduleSettingsRepository;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

/**
 * Horario de atención de la clínica: días habilitados y varios tramos por día.
 *
 * Protegido por el permiso Shield `View:HorarioAtencionPage`, asignado a
 * `super_admin`. El horario guardado alimenta `ClinicHoursProvider`, que es lo
 * que valida la agenda (#7); el carril de `booking-slots` puede reemplazar esa
 * fuente sin tocar esta pantalla.
 *
 * @property-read Schema $form
 */
class HorarioAtencion extends Page
{
    public const string PERMISSION = 'View:HorarioAtencionPage';

    protected static ?string $slug = 'horario-atencion';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    protected static ?int $navigationSort = 3;

    /**
     * Fuera del menú desde #35: el horario se edita en
     * «Configuración → Agenda». La ruta se conserva para enlaces y pruebas.
     */
    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.pages.horario-atencion';

    /**
     * @var array<string, mixed>
     */
    public ?array $data = [];

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return NavigationGroup::Agenda;
    }

    public static function getNavigationLabel(): string
    {
        return __('sigcm.clinic_settings.nav');
    }

    public function getTitle(): string
    {
        return __('sigcm.clinic_settings.title');
    }

    public function getSubheading(): ?string
    {
        return __('sigcm.clinic_settings.subtitle');
    }

    public static function canAccess(): bool
    {
        return Auth::user()?->can(self::PERMISSION) ?? false;
    }

    public function mount(): void
    {
        $this->form->fill(['week' => $this->weekForForm()]);
    }

    /**
     * Define el esquema del formulario de ajustes.
     */
    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('sigcm.clinic_settings.section'))
                    ->description(__('sigcm.clinic_settings.section_desc'))
                    ->schema([
                        Repeater::make('week')
                            ->hiddenLabel()
                            ->addable(false)
                            ->deletable(false)
                            ->reorderable(false)
                            ->columns(1)
                            ->itemLabel(fn (array $state): string => (string) __('sigcm.schedule.weekdays_short.'.($state['day'] ?? 1)))
                            ->schema([
                                Toggle::make('is_open')
                                    ->label(__('sigcm.clinic_settings.is_open'))
                                    ->live(),
                                Repeater::make('openings')
                                    ->label(__('sigcm.clinic_settings.openings'))
                                    ->schema([
                                        TimePicker::make('opens_at')
                                            ->label(__('sigcm.clinic_settings.opens_at'))
                                            ->seconds(false)
                                            ->required(),
                                        TimePicker::make('closes_at')
                                            ->label(__('sigcm.clinic_settings.closes_at'))
                                            ->seconds(false)
                                            ->required(),
                                    ])
                                    ->columns(2)
                                    ->addActionLabel(__('sigcm.clinic_settings.add_range'))
                                    ->defaultItems(1)
                                    ->visible(fn (Get $get): bool => (bool) $get('is_open')),
                            ]),
                    ]),
            ])
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('guardarHorario')
                ->label(__('sigcm.clinic_settings.save'))
                ->icon(Heroicon::OutlinedCheckCircle)
                ->action(fn () => $this->save()),
        ];
    }

    public function save(): void
    {
        $state = $this->form->getState();

        $weekly = array_fill(1, 7, []);

        foreach (($state['week'] ?? []) as $row) {
            $day = (int) ($row['day'] ?? 0);

            if ($day < 1 || $day > 7 || ! ($row['is_open'] ?? false)) {
                continue;
            }

            foreach (($row['openings'] ?? []) as $opening) {
                $opens = substr((string) ($opening['opens_at'] ?? ''), 0, 5);
                $closes = substr((string) ($opening['closes_at'] ?? ''), 0, 5);

                if ($opens === '' || $closes === '' || $opens >= $closes) {
                    Notification::make()
                        ->title(__('sigcm.clinic_settings.invalid_range'))
                        ->danger()
                        ->send();

                    return;
                }

                $weekly[$day][] = ['opens_at' => $opens, 'closes_at' => $closes];
            }

            if ($weekly[$day] === []) {
                Notification::make()
                    ->title(__('sigcm.clinic_settings.range_required', [
                        'day' => __('sigcm.schedule.weekdays_short.'.$day),
                    ]))
                    ->danger()
                    ->send();

                return;
            }
        }

        app(ClinicScheduleSettingsRepository::class)->put(ClinicScheduleSettings::fromArray($weekly));

        Notification::make()
            ->title(__('sigcm.clinic_settings.saved'))
            ->success()
            ->send();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function weekForForm(): array
    {
        $settings = app(ClinicScheduleSettingsRepository::class)->get();
        $rows = [];

        foreach (range(1, 7) as $day) {
            $openings = $settings->forDay($day);

            $rows[] = [
                'day' => $day,
                'is_open' => $openings !== [],
                'openings' => $openings !== [] ? $openings : [['opens_at' => '08:00', 'closes_at' => '12:00']],
            ];
        }

        return $rows;
    }
}
