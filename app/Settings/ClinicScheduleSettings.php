<?php

declare(strict_types=1);

namespace App\Settings;

/**
 * Horario de atención de la clínica.
 *
 * Forma compatible con un Settings de `spatie/laravel-settings`: es un objeto
 * serializable con propiedades públicas tipadas. Mientras ese paquete no esté
 * instalado (y `composer.json` esté fuera del carril de agenda), la persistencia
 * la resuelve {@see ClinicScheduleSettingsRepository} sobre `clinic_settings`.
 * Cuando entre el carril de `booking-slots`, basta con repuntar el repositorio.
 */
final class ClinicScheduleSettings
{
    /**
     * @param  array<int, list<array{opens_at: string, closes_at: string}>>  $openings
     */
    public function __construct(public array $openings = []) {}

    /**
     * Horario por defecto de `config/sigcm.php`: un tramo por día habilitado.
     */
    public static function defaults(): self
    {
        $days = (array) config('sigcm.appointments.business_hours.days', [1, 2, 3, 4, 5, 6]);
        $opens = (string) config('sigcm.appointments.business_hours.opens_at', '08:00');
        $closes = (string) config('sigcm.appointments.business_hours.closes_at', '19:00');

        $openings = array_fill(1, 7, []);

        foreach (array_map('intval', $days) as $day) {
            if ($day >= 1 && $day <= 7) {
                $openings[$day] = [['opens_at' => $opens, 'closes_at' => $closes]];
            }
        }

        return new self($openings);
    }

    /**
     * @return list<array{opens_at: string, closes_at: string}>
     */
    public function forDay(int $isoWeekday): array
    {
        $openings = $this->openings[$isoWeekday] ?? [];

        usort($openings, static fn (array $a, array $b): int => strcmp($a['opens_at'], $b['opens_at']));

        return $openings;
    }

    public function isOpenOn(int $isoWeekday): bool
    {
        return $this->forDay($isoWeekday) !== [];
    }

    /**
     * Indica si la hora (H:i) cae dentro de algún tramo del día.
     */
    public function coversTime(int $isoWeekday, string $time): bool
    {
        foreach ($this->forDay($isoWeekday) as $opening) {
            if ($time >= $opening['opens_at'] && $time <= $opening['closes_at']) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, list<array{opens_at: string, closes_at: string}>>  $openings
     */
    /**
     * @param  array<int|string, array<int, mixed>>  $openings
     */
    public static function fromArray(array $openings): self
    {
        $normalized = array_fill(1, 7, []);

        foreach (range(1, 7) as $day) {
            foreach ($openings[$day] ?? [] as $opening) {
                if (! is_array($opening)) {
                    continue;
                }

                $opens = substr((string) ($opening['opens_at'] ?? ''), 0, 5);
                $closes = substr((string) ($opening['closes_at'] ?? ''), 0, 5);

                if ($opens === '' || $closes === '' || $opens >= $closes) {
                    continue;
                }

                $normalized[$day][] = ['opens_at' => $opens, 'closes_at' => $closes];
            }
        }

        return new self($normalized);
    }

    /**
     * @return array<int, list<array{opens_at: string, closes_at: string}>>
     */
    public function toArray(): array
    {
        return $this->openings;
    }
}
