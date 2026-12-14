<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Scopes\CobrosSiteScope;
use App\Models\Scopes\SiteScope;
use Database\Factories\CashSessionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Walter\Cobros\CobrosServiceProvider;
use Walter\Cobros\Enums\PaymentMethod;
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Models\Payment;

/**
 * Caja diaria de un cajero en una sede (#40, FIN-04).
 *
 * Una sola caja abierta por usuario y sede (índice único parcial en la base).
 * Al cerrar se congelan los totales por método y la diferencia, y la caja deja
 * de aceptar cambios.
 *
 * @property int $id
 * @property int $user_id
 * @property int $site_id
 * @property string $status
 * @property Carbon $opened_at
 * @property Carbon|null $closed_at
 * @property int $opening_cents
 */
#[ScopedBy([SiteScope::class])]
#[Fillable([
    'user_id',
    'site_id',
    'status',
    'opened_at',
    'opening_cents',
    'closed_at',
    'expected_cash_cents',
    'counted_cash_cents',
    'difference_cents',
    'totals_by_method',
    'closing_notes',
    'closed_by',
])]
class CashSession extends Model
{
    /** @use HasFactory<CashSessionFactory> */
    use HasFactory;

    public const string STATUS_OPEN = 'open';

    public const string STATUS_CLOSED = 'closed';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
            'opening_cents' => 'integer',
            'expected_cash_cents' => 'integer',
            'counted_cash_cents' => 'integer',
            'difference_cents' => 'integer',
            'totals_by_method' => 'array',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * Pagos de la caja **sin el scope de sede**.
     *
     * El dinero de una caja no depende de quién la esté mirando: un
     * `super_admin` con otra sede elegida vería cero pagos y cerraría con
     * totales corruptos. La autorización de la caja ya la hace
     * `CashSessionPolicy` + `SiteScope`.
     *
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        /** @var class-string<Payment> $paymentModel */
        $paymentModel = CobrosServiceProvider::paymentModel();

        /** @var HasMany<Payment, $this> $relation */
        $relation = $this->hasMany($paymentModel, 'cash_session_id')
            ->withoutGlobalScope(CobrosSiteScope::class);

        return $relation;
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN;
    }

    public function isClosed(): bool
    {
        return $this->status === self::STATUS_CLOSED;
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_OPEN);
    }

    /**
     * Caja abierta de ese usuario en esa sede.
     */
    public static function openFor(int $userId, int $siteId): ?self
    {
        return static::query()
            ->withoutGlobalScope(SiteScope::class)
            ->open()
            ->where('user_id', $userId)
            ->where('site_id', $siteId)
            ->first();
    }

    /**
     * Totales por método: al cerrar se usan los congelados; abierta, los vivos.
     *
     * @return array<string, int>
     */
    public function totals(): array
    {
        /** @var array<string, int>|null $frozen */
        $frozen = $this->totals_by_method;

        return $frozen ?? $this->totalsByMethod();
    }

    /**
     * Totales por método de los pagos completados de la caja.
     *
     * @return array<string, int>
     */
    public function totalsByMethod(): array
    {
        /** @var class-string<Payment> $paymentModel */
        $paymentModel = CobrosServiceProvider::paymentModel();

        // Consulta directa sin scopes globales: `payments()` puede heredar el
        // scope de sede al resolver la relación y devolvería cero para un
        // observador de otra sede, corrompiendo el cierre.
        /** @var array<string, int> $totals */
        $totals = $paymentModel::query()
            ->withoutGlobalScopes()
            ->where('cash_session_id', $this->getKey())
            ->where('status', PaymentStatus::Completed->value)
            ->selectRaw('method, SUM(amount_cents) as total')
            ->groupBy('method')
            ->pluck('total', 'method')
            ->map(fn ($value): int => (int) $value)
            ->all();

        return $totals;
    }

    /**
     * Efectivo esperado: apertura + pagos en efectivo completados.
     */
    public function expectedCashCents(): int
    {
        return $this->opening_cents + (int) ($this->totalsByMethod()[PaymentMethod::Cash->value] ?? 0);
    }

    /**
     * Cierra la caja congelando totales y diferencia.
     *
     * @param  array<string, int>|null  $totals
     */
    public function close(int $countedCents, ?string $notes, ?int $closedBy, ?array $totals = null): void
    {
        $totals ??= $this->totalsByMethod();
        $expected = $this->opening_cents + (int) ($totals[PaymentMethod::Cash->value] ?? 0);

        $this->forceFill([
            'status' => self::STATUS_CLOSED,
            'closed_at' => now(),
            'expected_cash_cents' => $expected,
            'counted_cash_cents' => $countedCents,
            'difference_cents' => $countedCents - $expected,
            'totals_by_method' => $totals,
            'closing_notes' => $notes,
            'closed_by' => $closedBy,
        ])->save();
    }
}
