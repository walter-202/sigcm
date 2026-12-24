<?php

declare(strict_types=1);

namespace Walter\Inventory\Data;

/**
 * Línea atómica para dispensación en lote (p. ej. ítems de una receta o procedimiento).
 */
final readonly class DispenseLine
{
    public function __construct(
        public int $itemId,
        public int $quantity,
        public ?string $batchNumber = null,
        public ?string $reason = null,
    ) {}
}
