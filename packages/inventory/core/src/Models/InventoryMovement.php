<?php

declare(strict_types=1);

namespace Walter\Inventory\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Walter\Inventory\Enums\MovementType;

/**
 * Movimiento de kardex append-only para trazabilidad de entradas, dispensaciones y mermas.
 *
 * @property int $id
 * @property int $inventory_item_id
 * @property MovementType $movement_type
 * @property int $quantity_delta
 * @property int $balance_before
 * @property int $balance_after
 * @property string|null $batch_number
 * @property string|null $reference_type
 * @property int|null $reference_id
 * @property int|null $performed_by
 * @property string|null $reason
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $created_at
 */
class InventoryMovement extends Model
{
    protected $table = 'inventory_movements';

    public $timestamps = false;

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'movement_type' => MovementType::class,
            'quantity_delta' => 'integer',
            'balance_before' => 'integer',
            'balance_after' => 'integer',
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<InventoryItem, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }
}
