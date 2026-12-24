<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tenantColumn = (string) config('inventory.tenant.column', 'site_id');

        if (! Schema::hasTable('inventory_items')) {
            Schema::create('inventory_items', function (Blueprint $table) use ($tenantColumn): void {
                $table->id();
                $table->unsignedBigInteger($tenantColumn)->nullable()->index();
                $table->string('item_type', 32)->default('medication');
                $table->string('sku', 64);
                $table->string('barcode', 64)->nullable()->index();
                $table->string('name', 180);
                $table->string('category', 80)->nullable();
                $table->string('unit', 32)->default('unidad');
                $table->unsignedInteger('stock_quantity')->default(0);
                $table->unsignedInteger('min_quantity')->default(0);
                $table->string('batch_number', 64)->nullable();
                $table->date('expires_at')->nullable()->index();
                $table->unsignedBigInteger('unit_cost_cents')->default(0);
                $table->unsignedBigInteger('unit_price_cents')->default(0);
                $table->string('currency', 3)->default('BOB');
                $table->string('supplier', 120)->nullable();
                $table->boolean('is_active')->default(true);
                $table->json('metadata')->nullable();
                $table->timestampsTz();

                $table->unique([$tenantColumn, 'sku'], 'inventory_items_tenant_sku_unique');
                $table->index([$tenantColumn, 'item_type', 'is_active'], 'inventory_items_tenant_type_idx');
            });
        }

        if (! Schema::hasTable('inventory_movements')) {
            Schema::create('inventory_movements', function (Blueprint $table) use ($tenantColumn): void {
                $table->id();
                $table->unsignedBigInteger($tenantColumn)->nullable()->index();
                $table->foreignId('inventory_item_id')->constrained('inventory_items')->restrictOnDelete();
                $table->string('movement_type', 32);
                $table->integer('quantity_delta');
                $table->unsignedInteger('balance_before');
                $table->unsignedInteger('balance_after');
                $table->string('batch_number', 64)->nullable();
                $table->string('reference_type', 120)->nullable();
                $table->unsignedBigInteger('reference_id')->nullable();
                $table->unsignedBigInteger('performed_by')->nullable();
                $table->string('reason', 300)->nullable();
                $table->json('metadata')->nullable();
                $table->timestampTz('created_at')->useCurrent();

                $table->index(['inventory_item_id', 'created_at'], 'inventory_movements_item_date_idx');
                $table->index(['reference_type', 'reference_id'], 'inventory_movements_ref_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_movements');
        Schema::dropIfExists('inventory_items');
    }
};
