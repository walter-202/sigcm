<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Credenciales por sede y driver, cifradas con `APP_KEY`.
 *
 * `payload` usa el cast `encrypted:array`: los certificados y llaves quedan
 * dentro del JSON cifrado, nunca en claro en disco ni en logs. `public_config`
 * guarda lo que sí puede verse (URL base, máscara de cuenta) y `fingerprint` la
 * huella del material público para detectar rotaciones.
 */
return new class extends Migration
{
    public function up(): void
    {
        $tenant = config('cobros.tenant.column', 'site_id');

        Schema::create('cobros_credentials', function (Blueprint $table) use ($tenant): void {
            $table->id();

            $table->unsignedBigInteger($tenant)->nullable()->index();
            $table->string('driver', 60);
            $table->string('environment', 20)->default('production');

            $table->text('payload');
            $table->json('public_config')->nullable();
            $table->string('fingerprint', 64)->nullable();

            $table->timestampTz('rotated_at')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->boolean('is_active')->default(true);

            $table->timestampsTz();

            $table->unique([$tenant, 'driver', 'environment'], 'cobros_credentials_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cobros_credentials');
    }
};
