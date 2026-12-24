<?php

declare(strict_types=1);

namespace Walter\Inventory\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use Walter\Inventory\Enums\ItemType;
use Walter\Inventory\Enums\MovementType;
use Walter\Inventory\Tests\TestCase;

final class InventoryEnumsTest extends TestCase
{
    #[Test]
    public function resuelve_etiquetas_en_espanol_para_tipos_e_items(): void
    {
        self::assertSame('Medicamento', ItemType::Medication->label());
        self::assertSame('Material / Insumo', ItemType::Material->label());
        self::assertSame('Dispensación', MovementType::DispenseOut->label());
        self::assertSame('Merma / Baja', MovementType::WasteOut->label());
    }
}
