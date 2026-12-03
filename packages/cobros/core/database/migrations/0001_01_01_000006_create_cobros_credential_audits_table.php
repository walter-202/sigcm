<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Auditoría de credenciales: solo acción, actor, IP y huellas. Nunca el secreto.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cobros_credential_audits', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('credential_id')->nullable()->constrained('cobros_credentials')->restrictOnDelete();
            $table->string('driver', 60);
            $table->string('action', 20);
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('previous_fingerprint', 64)->nullable();
            $table->string('new_fingerprint', 64)->nullable();
            $table->timestampsTz();

            $table->index(['driver', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cobros_credential_audits');
    }
};
