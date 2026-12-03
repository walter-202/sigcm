<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Settings\SettingsReader;
use Database\Factories\ServiceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Servicio del catálogo clínico (#37).
 *
 * La duración alimenta la agenda y el precio vigente el cobro. El precio se
 * administra en {@see ServicePrice} por sede y vigencia.
 *
 * @property int $id
 * @property string $name
 * @property string|null $specialty
 * @property int $duration_minutes
 * @property bool $is_active
 */
#[Fillable([
    'name',
    'specialty',
    'duration_minutes',
    'description',
    'is_active',
])]
class Service extends Model
{
    /** @use HasFactory<ServiceFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'duration_minutes' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return HasMany<ServicePrice, $this>
     */
    public function prices(): HasMany
    {
        return $this->hasMany(ServicePrice::class);
    }

    /**
     * Precio vigente para una sede en una fecha.
     *
     * Devuelve el precio específico de la sede si existe y, si no, el base
     * (`site_id` nulo). Nunca mezcla sedes.
     */
    public function priceFor(?int $siteId, ?Carbon $on = null): ?ServicePrice
    {
        $on ??= Carbon::today();

        return $this->prices()
            ->vigente($on)
            ->where(function (Builder $query) use ($siteId): void {
                $query->where('site_id', $siteId);

                if ($siteId !== null) {
                    $query->orWhereNull('site_id');
                }
            })
            ->orderByRaw('site_id IS NULL') // primero el específico de la sede
            ->orderByDesc('valid_from')
            ->first();
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Duración configurable del servicio, con respaldo a los ajustes de agenda.
     */
    public function effectiveDuration(): int
    {
        $duration = (int) $this->duration_minutes;

        return $duration > 0
            ? $duration
            : app(SettingsReader::class)->slotMinutes();
    }
}
