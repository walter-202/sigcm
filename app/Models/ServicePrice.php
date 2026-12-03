<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\ServicePriceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Money;

/**
 * Precio de un servicio por sede y vigencia (#37).
 *
 * Se guarda en NUMERIC(12,2) y BOB, como pide el issue; para el cobro se
 * convierte a centavos con {@see Money::ofDecimal()}.
 *
 * @property int $id
 * @property int $service_id
 * @property int|null $site_id
 * @property string $price
 * @property string $currency
 * @property Carbon $valid_from
 * @property Carbon|null $valid_to
 */
#[Fillable([
    'service_id',
    'site_id',
    'price',
    'currency',
    'valid_from',
    'valid_to',
])]
class ServicePrice extends Model
{
    /** @use HasFactory<ServicePriceFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'valid_from' => 'date',
            'valid_to' => 'date',
        ];
    }

    /**
     * @return BelongsTo<Service, $this>
     */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    /**
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * Precios vigentes en la fecha indicada.
     */
    public function scopeVigente(Builder $query, ?Carbon $on = null): Builder
    {
        $on = ($on ?? Carbon::today())->toDateString();

        return $query
            ->where('valid_from', '<=', $on)
            ->where(function (Builder $sub) use ($on): void {
                $sub->whereNull('valid_to')->orWhere('valid_to', '>=', $on);
            });
    }

    /**
     * Monto en centavos para el cobro.
     */
    public function toMoney(): Money
    {
        return Money::ofDecimal((string) $this->price, (string) $this->currency);
    }

    /**
     * Precio formateado «Bs 150,00».
     */
    public function formatted(): string
    {
        return $this->toMoney()->format();
    }

    /**
     * ¿El precio ya tiene cobros asociados? Entonces es histórico y no se toca.
     */
    public function hasCharges(): bool
    {
        return Charge::query()
            ->where('service_price_id', $this->getKey())
            ->exists();
    }

    public function isOpenEnded(): bool
    {
        return $this->valid_to === null;
    }
}
