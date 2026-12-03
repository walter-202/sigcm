<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Avisos recibidos de los bancos, siempre redactados.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cobros_webhook_calls', function (Blueprint $table): void {
            $table->id();

            $table->string('driver', 60);
            $table->unsignedBigInteger(config('cobros.tenant.column', 'site_id'))->nullable()->index();
            $table->string('verdict', 40);
            $table->string('external_id', 180)->nullable();
            $table->json('payload_redacted')->nullable();
            $table->unsignedBigInteger('payment_id')->nullable();
            $table->unsignedSmallInteger('process_attempts')->default(0);
            $table->timestampTz('processed_at')->nullable();
            $table->text('error')->nullable();
            $table->timestampsTz();

            $table->index(['driver', 'external_id']);
            $table->index([config('cobros.tenant.column', 'site_id'), 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cobros_webhook_calls');
    }
};
