<?php

declare(strict_types=1);

namespace App\Support\Appointments;

use App\Settings\AgendaSettings;
use App\Settings\ClinicScheduleSettings;
use App\Settings\ClinicScheduleSettingsRepository;
use App\Support\Appointments\Contracts\ClinicHoursProvider;
use App\Support\Settings\SettingsReader;
use Carbon\CarbonInterface;

/**
 * Horario de atención administrable desde «Configuración → Agenda».
 *
 * Implementación por defecto de {@see ClinicHoursProvider}. Lee
 * `AgendaSettings::openings` (con caché) y, si el ajuste aún no existe en una
 * base a medio migrar, cae al horario de `config/sigcm.php`.
 *
 * El contrato no cambia: `ReservarCita`/`ReprogramarCita` siguen consumiendo
 * `ClinicHoursProvider`, y el carril de `booking-slots` puede reemplazarlo con
 * horarios por médico, por sede y con excepciones.
 */
final class SettingsClinicHoursProvider implements ClinicHoursProvider
{
    public function __construct(private readonly SettingsReader $reader) {}

    public function isOpenOn(int $isoWeekday): bool
    {
        return $this->settings()->isOpenOn($isoWeekday);
    }

    /**
     * @return list<array{opens_at: string, closes_at: string}>
     */
    public function openingsFor(int $isoWeekday): array
    {
        return $this->settings()->forDay($isoWeekday);
    }

    public function covers(CarbonInterface $moment): bool
    {
        return $this->settings()->coversTime($moment->isoWeekday(), $moment->format('H:i'));
    }

    public function summary(): string
    {
        $settings = $this->settings();
        $names = collect(range(1, 7))
            ->mapWithKeys(static fn (int $day): array => [$day => (string) __('sigcm.schedule.weekdays_short.'.$day)])
            ->all();

        $parts = [];

        foreach (range(1, 7) as $day) {
            $openings = $settings->forDay($day);

            if ($openings === []) {
                continue;
            }

            $ranges = collect($openings)
                ->map(static fn (array $opening): string => "{$opening['opens_at']}–{$opening['closes_at']}")
                ->implode(', ');

            $parts[] = "{$names[$day]} {$ranges}";
        }

        return $parts === []
            ? __('sigcm.schedule.form.always_closed')
            : implode(' · ', $parts);
    }

    /**
     * Horario de atención vigente, ya normalizado por día ISO-8601.
     */
    public function settings(): ClinicScheduleSettings
    {
        return app(ClinicScheduleSettingsRepository::class)->get();
    }

    /**
     * Ajustes crudos de agenda (duración, tolerancias).
     */
    public function agenda(): AgendaSettings
    {
        return $this->reader->agenda();
    }
}
