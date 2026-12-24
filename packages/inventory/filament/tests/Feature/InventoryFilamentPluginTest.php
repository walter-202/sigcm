<?php

declare(strict_types=1);

namespace Walter\Inventory\Filament\Tests\Feature;

use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Walter\Inventory\Enums\ItemType;
use Walter\Inventory\Filament\Resources\InventoryItems\InventoryItemResource;
use Walter\Inventory\Filament\Resources\InventoryItems\Pages\CreateInventoryItem;
use Walter\Inventory\Filament\Resources\InventoryItems\Pages\ListInventoryItems;
use Walter\Inventory\Filament\Tests\TestCase;
use Walter\Inventory\Filament\Widgets\InventoryAlertsWidget;
use Walter\Inventory\Models\InventoryItem;

final class InventoryFilamentPluginTest extends TestCase
{
    #[Test]
    public function lista_items_ejecuta_ingreso_y_dispensacion_y_renderiza_widget_de_alertas(): void
    {
        $this->actingAsAdmin();

        self::assertTrue(Filament::getCurrentPanel()?->hasPlugin('filament-inventory') ?? false);
        self::assertSame('Farmacia', InventoryItemResource::getNavigationGroup());

        $item = InventoryItem::query()->create([
            'site_id' => 1,
            'item_type' => ItemType::Medication,
            'sku' => 'AMOX-500',
            'name' => 'Amoxicilina 500mg',
            'stock_quantity' => 5,
            'min_quantity' => 4,
            'expires_at' => Carbon::today()->addMonths(4),
            'is_active' => true,
        ]);

        $other = $item->replicate()->forceFill(['site_id' => 2, 'sku' => 'OTRO']);
        $other->save();

        Livewire::test(ListInventoryItems::class)
            ->assertCanNotSeeTableRecords([$other])
            ->assertCanSeeTableRecords([$item])
            ->callTableAction('receive', $item, [
                'quantity' => 10,
                'batch_number' => 'LOT-99',
                'reason' => 'Reposición',
            ])
            ->assertNotified();

        self::assertSame(15, $item->fresh()->stock_quantity);

        Livewire::test(ListInventoryItems::class)
            ->callTableAction('dispense', $item, [
                'quantity' => 12,
                'reason' => 'Receta #14',
            ])
            ->assertNotified();

        self::assertSame(3, $item->fresh()->stock_quantity);

        Livewire::test(InventoryAlertsWidget::class)
            ->assertOk();
    }

    #[Test]
    public function el_alta_registra_existencias_en_el_kardex_de_la_sede_actual(): void
    {
        $this->actingAsAdmin();
        Livewire::test(CreateInventoryItem::class)
            ->fillForm(['sku' => 'MAT-DEMO', 'name' => 'Material demo', 'stock_quantity' => 8])
            ->call('create')
            ->assertHasNoFormErrors();

        $item = InventoryItem::query()->where('sku', 'MAT-DEMO')->sole();
        self::assertSame(1, $item->tenantId());
        self::assertSame(8, $item->stock_quantity);
        $movement = $item->movements()->sole();
        self::assertSame(0, $movement->balance_before);
        self::assertSame(8, $movement->balance_after);
        self::assertSame(1, $movement->site_id);
    }
}
