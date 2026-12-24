<?php

declare(strict_types=1);

namespace Walter\Inventory\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Walter\Inventory\Enums\ItemType;

/**
 * Ítem de inventario (medicamento, material o consumible) con control de lote y vencimiento.
 *
 * @property int $id
 * @property ItemType $item_type
 * @property string $sku
 * @property string|null $barcode
 * @property string $name
 * @property string|null $category
 * @property string $unit
 * @property int $stock_quantity
 * @property int $min_quantity
 * @property string|null $batch_number
 * @property Carbon|null $expires_at
 * @property int $unit_cost_cents
 * @property int $unit_price_cents
 * @property string $currency
 * @property string|null $supplier
 * @property bool $is_active
 * @property array<string, mixed>|null $metadata
 */
class InventoryItem extends Model
{
    protected $table = 'inventory_items';

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'item_type' => ItemType::class,
            'stock_quantity' => 'integer',
            'min_quantity' => 'integer',
            'expires_at' => 'date',
            'unit_cost_cents' => 'integer',
            'unit_price_cents' => 'integer',
            'is_active' => 'boolean',
            'metadata' => 'array',
        ];
    }

    public static function tenantColumn(): string
    {
        return (string) config('inventory.tenant.column', 'site_id');
    }

    /**
     * @return HasMany<InventoryMovement, $this>
     */
    public function movements(): HasMany
    {
        return $this->hasMany(InventoryMovement::class, 'inventory_item_id');
    }

    public function isExpired(?CarbonInterface $today = null): bool
    {
        if ($this->expires_at === null) {
            return false;
        }

        $reference = ($today ?? Carbon::today())->copy()->startOfDay();

        return $this->expires_at->copy()->startOfDay()->lt($reference);
    }

    public function isLowStock(): bool
    {
        return $this->is_active && $this->stock_quantity <= $this->min_quantity;
    }

    public function tenantId(): ?int
    {
        $value = $this->getAttribute(self::tenantColumn());

        return $value === null ? null : (int) $value;
    }
}
