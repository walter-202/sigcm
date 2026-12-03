<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cobros: documento que agrupa los intentos de pago de un concepto.
 *
 * `amount_cents` viaja en centavos (el catálogo de servicios #37 sigue en
 * NUMERIC); `site_id` es el tenant configurable del paquete.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cobros_charges', function (Blueprint $table): void {
            $table->id();

            $table->unsignedBigInteger(config('cobros.tenant.column', 'site_id'))->nullable()->index();
            $table->string('tenant_type', 100)->nullable();

            $table->ulid('public_id')->unique();
            $table->string('status', 24)->default('open');
            $table->string('currency', 3)->default('BOB');
            $table->unsignedBigInteger('amount_cents');
            $table->unsignedBigInteger('paid_amount_cents')->default(0);

            $table->string('concept', 180);
            $table->string('reference', 120)->nullable();
            $table->nullableMorphs('payable');

            $table->json('metadata')->nullable();
            $table->timestampTz('paid_at')->nullable();
            $table->timestampTz('voided_at')->nullable();
            $table->string('void_reason', 255)->nullable();

            $table->timestampsTz();

            $table->index([config('cobros.tenant.column', 'site_id'), 'status']);
            $table->index('reference');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cobros_charges');
    }
};
