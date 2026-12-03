<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Intentos de llamada al banco (crear, consultar, anular), redactados.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cobros_attempts', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('payment_id')->nullable()->constrained('cobros_payments')->restrictOnDelete();
            $table->unsignedBigInteger(config('cobros.tenant.column', 'site_id'))->nullable()->index();

            $table->string('driver', 60);
            $table->string('action', 40);
            $table->string('outcome', 40);
            $table->unsignedSmallInteger('duration_ms')->nullable();
            $table->json('request_redacted')->nullable();
            $table->json('response_redacted')->nullable();
            $table->string('error_code', 80)->nullable();
            $table->timestampsTz();

            $table->index(['driver', 'action', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cobros_attempts');
    }
};
