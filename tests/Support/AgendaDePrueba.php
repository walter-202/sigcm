<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class AgendaDePrueba
{
    /** @return array{starts_at: string, ends_at: string} */
    public static function paraCobro(int $doctorId): array
    {
        return self::intervaloLibre($doctorId, Carbon::tomorrow()->setTime(9, 0)->toDateTimeString(), 45);
    }

    /**
     * El seeder ocupa las 09:00 del día real aunque el test viaje en el tiempo.
     * Conservamos el día del escenario y buscamos una franja sin solapamientos.
     *
     * @return array{starts_at: string, ends_at: string}
     */
    public static function intervaloLibre(int $doctorId, string $desde, int $minutos): array
    {
        if ($minutos < 1) {
            throw new RuntimeException('La duración debe ser positiva.');
        }

        $inicio = Carbon::parse($desde, 'America/La_Paz');

        while ($inicio->hour < 17) {
            $fin = $inicio->copy()->addMinutes($minutos);
            $ocupado = DB::table('appointments')
                ->where('doctor_id', $doctorId)
                ->where('starts_at', '<', $fin->toIso8601String())
                ->where('ends_at', '>', $inicio->toIso8601String())
                ->exists();

            if (! $ocupado) {
                return [
                    'starts_at' => $inicio->toDateTimeString(),
                    'ends_at' => $fin->toDateTimeString(),
                ];
            }

            $inicio = $fin;
        }

        throw new RuntimeException("Sin intervalo disponible para el médico {$doctorId} desde {$desde}.");
    }
}
