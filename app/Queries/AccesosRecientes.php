<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\AccessEvent;
use App\Support\Sites\ClinicTimezone;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

final class AccesosRecientes
{
    /**
     * El registro global contiene todos los ID. Se compara también la fila
     * extra de «Siguiente» porque las fechas pueden llegar fuera de orden.
     * Si no coincide, el llamador debe consultar todo el historial.
     *
     * @param  Builder<AccessEvent>  $query
     * @return Collection<int,AccessEvent>|null
     */
    public function primeraPagina(Builder $query, int $limit): ?Collection
    {
        $ids = DB::table('access_event_ids')->orderByDesc('id')->limit($limit)->pluck('id')->all();
        $end = CarbonImmutable::now(ClinicTimezone::DEFAULT)->startOfMonth()->addMonth();
        $recent = (clone $query)
            ->where('occurred_at', '>=', $end->subMonths(6)->toIso8601String())
            ->where('occurred_at', '<', $end->toIso8601String())
            ->limit($limit)->get();

        return $recent->modelKeys() === $ids ? $recent : null;
    }
}
