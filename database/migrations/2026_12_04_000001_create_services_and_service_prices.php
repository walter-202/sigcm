<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Catálogo de servicios y sus precios por sede y vigencia (#37, FIN-01).
 *
 * El precio se guarda en NUMERIC(12,2) tal como pide el issue; el cobro lo
 * convierte a centavos con `Money::ofDecimal()`. La vigencia se protege con una
 * restricción EXCLUDE para que dos precios del mismo servicio y sede no se
 * solapen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('services', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 150);
            $table->string('specialty', 120)->nullable();
            $table->unsignedSmallInteger('duration_minutes')->default(30);
            $table->string('description', 255)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();

            $table->index('is_active');
        });

        Schema::create('service_prices', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('service_id')->constrained('services')->restrictOnDelete();
            // Sede del precio; `null` significa «precio base para todas».
            $table->unsignedBigInteger(config('cobros.tenant.column', 'site_id'))->nullable()->index();

            $table->decimal('price', 12, 2);
            $table->string('currency', 3)->default('BOB');

            $table->date('valid_from');
            $table->date('valid_to')->nullable();
            $table->timestampsTz();

            $table->index(['service_id', 'valid_from']);
        });

        // Un precio de cero o negativo no es un precio: se corta en la base.
        DB::statement('ALTER TABLE service_prices ADD CONSTRAINT ck_service_prices_price_positive CHECK (price > 0)');

        // Postgres necesita btree_gist para combinar la igualdad de columnas con
        // el solapamiento de rangos en un EXCLUDE.
        DB::statement('CREATE EXTENSION IF NOT EXISTS btree_gist');

        // Dos vigencias del mismo servicio y sede no pueden solaparse.
        DB::statement(
            'ALTER TABLE service_prices
             ADD CONSTRAINT ex_service_prices_no_overlap
             EXCLUDE USING gist (
                 service_id WITH =,
                 (COALESCE('.config('cobros.tenant.column', 'site_id').", 0)) WITH =,
                 daterange(valid_from, COALESCE(valid_to, 'infinity'::date), '[]') WITH &&
             )"
        );
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE service_prices DROP CONSTRAINT IF EXISTS ex_service_prices_no_overlap');

        Schema::dropIfExists('service_prices');
        Schema::dropIfExists('services');
    }
};
