<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pagos: cada intento cobrado, en efectivo o por QR.
 *
 * El pago nace `processing` con un ULID como `idempotency_key`; el estado final
 * lo decide la consulta al banco, nunca el reloj local.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cobros_payments', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('charge_id')->constrained('cobros_charges')->restrictOnDelete();
            $table->unsignedBigInteger(config('cobros.tenant.column', 'site_id'))->nullable()->index();

            $table->ulid('public_id')->unique();
            $table->string('status', 24)->default('processing');
            $table->string('method', 24);
            $table->string('driver', 60)->nullable();

            $table->string('currency', 3)->default('BOB');
            $table->unsignedBigInteger('amount_cents');
            $table->unsignedBigInteger('received_cents')->nullable();
            $table->unsignedBigInteger('change_cents')->nullable();

            $table->string('idempotency_key', 120)->unique();
            $table->string('external_id', 180)->nullable();
            $table->string('reference', 120)->nullable();
            $table->string('receipt_number', 120)->nullable();

            $table->json('metadata')->nullable();
            $table->text('review_reason')->nullable();

            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('rejected_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('bank_expires_at')->nullable();
            $table->timestampTz('last_polled_at')->nullable();
            $table->unsignedSmallInteger('poll_attempts')->default(0);

            $table->timestampsTz();

            $table->unique(['driver', 'external_id']);
            $table->index(['status', 'last_polled_at']);
            $table->index(['charge_id', 'status']);
        });

        // Un mismo comprobante (referencia bancaria, transferencia) no puede
        // registrarse dos veces en la misma sede y método. El efectivo no lleva
        // referencia única y queda fuera del índice.
        $tenant = config('cobros.tenant.column', 'site_id');

        DB::statement(sprintf(
            'CREATE UNIQUE INDEX cobros_payments_tenant_method_reference_unique
             ON cobros_payments (%s, method, reference)
             WHERE method <> %s AND reference IS NOT NULL',
            $tenant,
            "'cash'",
        ));
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS cobros_payments_tenant_method_reference_unique');

        Schema::dropIfExists('cobros_payments');
    }
};
