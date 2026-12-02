<?php

declare(strict_types=1);

namespace App\Support\Appointments;

use App\Settings\ClinicScheduleSettings;
use App\Settings\ClinicScheduleSettingsRepository;
use App\Support\Appointments\Contracts\ClinicHoursProvider;
use Carbon\CarbonInterface;

/**
 * Horario de atención administrable desde `Ajustes de la clínica`.
 *
 * Implementación por defecto de {@see ClinicHoursProvider}. Lee el horario
 * guardado por {@see ClinicScheduleSettingsRepository} y, mientras no exista
 * configuración, cae a `config/sigcm.php`.
 *
 * El carril de `booking-slots` puede reemplazarla (horarios por médico, por sede
 * y excepciones) registrando otro binding de la interfaz.
 */
final class SettingsClinicHoursProvider implements ClinicHoursProvider
{
    public function __construct(private readonly ClinicScheduleSettingsRepository $repository) {}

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

    public function settings(): ClinicScheduleSettings
    {
        return $this->repository->get();
    }
}
