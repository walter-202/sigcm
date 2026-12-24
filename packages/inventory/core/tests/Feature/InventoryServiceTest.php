<?php

declare(strict_types=1);

namespace Walter\Inventory\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Walter\Inventory\Data\DispenseLine;
use Walter\Inventory\Enums\ItemType;
use Walter\Inventory\Enums\MovementType;
use Walter\Inventory\Events\LowStockDetected;
use Walter\Inventory\Events\StockDispensed;
use Walter\Inventory\Exceptions\InventoryException;
use Walter\Inventory\Models\InventoryItem;
use Walter\Inventory\Models\InventoryMovement;
use Walter\Inventory\Queries\InventoryAlertQuery;
use Walter\Inventory\Services\InventoryService;
use Walter\Inventory\Tests\TestCase;

final class InventoryServiceTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function ingresa_y_dispensa_registrando_kardex_y_alerta_de_stock_bajo(): void
    {
        Event::fake([StockDispensed::class, LowStockDetected::class]);

        $item = InventoryItem::query()->create([
            'site_id' => 1,
            'item_type' => ItemType::Medication,
            'sku' => 'MED-PARA-500',
            'name' => 'Paracetamol 500mg',
            'stock_quantity' => 5,
            'min_quantity' => 4,
            'expires_at' => Carbon::today()->addMonths(6),
            'is_active' => true,
        ]);

        $service = $this->app->make(InventoryService::class);
        $in = $service->receiveStock($item, 5, performedBy: 10, batchNumber: 'LOT-2026-A', reason: 'Compra');

        self::assertSame(MovementType::StockIn, $in->movement_type);
        self::assertSame(5, $in->balance_before);
        self::assertSame(10, $in->balance_after);

        $out = $service->dispense(
            item: $item,
            quantity: 7,
            performedBy: 12,
            reason: 'Dispensación receta #9',
            referenceType: 'prescription',
            referenceId: 9,
        );

        self::assertSame(MovementType::DispenseOut, $out->movement_type);
        self::assertSame(-7, $out->quantity_delta);
        self::assertSame(10, $out->balance_before);
        self::assertSame(3, $out->balance_after);
        self::assertSame('LOT-2026-A', $out->batch_number);
        self::assertSame(3, $item->fresh()->stock_quantity);

        Event::assertDispatched(StockDispensed::class, 1);
        Event::assertDispatched(LowStockDetected::class, 1);
    }

    #[Test]
    public function impide_dispensar_medicamentos_y_materiales_vencidos_o_sin_stock(): void
    {
        $expiredMaterial = InventoryItem::query()->create([
            'site_id' => 1,
            'item_type' => ItemType::Material,
            'sku' => 'MAT-GASA-01',
            'name' => 'Gasa estéril',
            'stock_quantity' => 20,
            'min_quantity' => 5,
            'expires_at' => Carbon::yesterday(),
            'is_active' => true,
        ]);

        $service = $this->app->make(InventoryService::class);

        try {
            $service->dispense($expiredMaterial, 1);
            self::fail('No debe dispensar un material vencido.');
        } catch (InventoryException $exception) {
            self::assertStringContainsString('vencido', $exception->getMessage());
        }

        // Lote atómico: si la segunda línea falla por stock insuficiente, la primera se revierte.
        $good = InventoryItem::query()->create([
            'site_id' => 1,
            'item_type' => ItemType::Medication,
            'sku' => 'MED-IBU-400',
            'name' => 'Ibuprofeno 400mg',
            'stock_quantity' => 10,
            'min_quantity' => 2,
            'expires_at' => Carbon::today()->addYear(),
            'is_active' => true,
        ]);

        $scarce = InventoryItem::query()->create([
            'site_id' => 1,
            'item_type' => ItemType::Consumable,
            'sku' => 'CON-JER-05',
            'name' => 'Jeringa 5ml',
            'stock_quantity' => 1,
            'min_quantity' => 2,
            'is_active' => true,
        ]);

        try {
            $service->dispenseBatch([
                new DispenseLine(itemId: (int) $good->getKey(), quantity: 4),
                new DispenseLine(itemId: (int) $scarce->getKey(), quantity: 5),
            ]);
            self::fail('El lote completo debió revertirse por stock insuficiente.');
        } catch (InventoryException $exception) {
            self::assertStringContainsString('insuficiente', $exception->getMessage());
        }

        self::assertSame(10, $good->fresh()->stock_quantity);
        self::assertSame(0, InventoryMovement::query()->count());
    }

    #[Test]
    public function calcula_alertas_por_sede_y_ejecuta_comando_de_revision(): void
    {
        InventoryItem::query()->create([
            'site_id' => 1,
            'item_type' => ItemType::Medication,
            'sku' => 'A-1',
            'name' => 'Vencido Sede 1',
            'stock_quantity' => 0,
            'min_quantity' => 5,
            'expires_at' => Carbon::yesterday(),
            'is_active' => true,
        ]);

        InventoryItem::query()->create([
            'site_id' => 1,
            'item_type' => ItemType::Material,
            'sku' => 'A-2',
            'name' => 'Por vencer Sede 1',
            'stock_quantity' => 50,
            'min_quantity' => 10,
            'expires_at' => Carbon::today()->addDays(10),
            'is_active' => true,
        ]);

        InventoryItem::query()->create([
            'site_id' => 2,
            'item_type' => ItemType::Medication,
            'sku' => 'B-1',
            'name' => 'Sede 2 aislado',
            'stock_quantity' => 1,
            'min_quantity' => 5,
            'expires_at' => Carbon::yesterday(),
            'is_active' => true,
        ]);

        $summarySite1 = $this->app->make(InventoryAlertQuery::class)->summary(tenantId: 1, warningDays: 30);

        self::assertSame(1, $summarySite1->lowStockCount);
        self::assertSame(1, $summarySite1->outOfStockCount);
        self::assertSame(1, $summarySite1->expiredCount);
        self::assertSame(1, $summarySite1->expiringSoonCount);

        $this->artisan('inventory:check-alerts', ['--tenant' => 1])
            ->assertExitCode(0);
    }

    #[Test]
    public function el_alta_respeta_la_sede_y_solo_abona_la_cantidad_inicial_indicada(): void
    {
        $service = $this->app->make(InventoryService::class);
        $attributes = ['site_id' => 2, 'item_type' => ItemType::Material, 'sku' => 'INS-01', 'name' => 'Insumo', 'stock_quantity' => 90];
        $item = $service->createItem($attributes, tenantId: 1, initialQuantity: 4, performedBy: 12);
        self::assertSame(1, $item->tenantId());
        self::assertSame(4, $item->stock_quantity);
        $movement = $item->movements()->sole();
        self::assertSame(4, $movement->quantity_delta);
        self::assertSame(12, $movement->performed_by);
    }
}
