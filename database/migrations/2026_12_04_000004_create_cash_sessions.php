<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Caja diaria por usuario y sede (#40, FIN-04).
 *
 * Una sola caja abierta por usuario y sede, garantizada por un índice único
 * parcial. Los totales se guardan al cerrar para que la caja cerrada sea
 * inmutable y el reporte no dependa de recalcular.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_sessions', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('site_id')->index();

            $table->string('status', 20)->default('open');
            $table->timestampTz('opened_at');
            $table->unsignedBigInteger('opening_cents')->default(0);
            $table->timestampTz('closed_at')->nullable();

            // Totales congelados al cerrar, por método.
            $table->unsignedBigInteger('expected_cash_cents')->nullable();
            $table->unsignedBigInteger('counted_cash_cents')->nullable();
            $table->bigInteger('difference_cents')->nullable();
            $table->json('totals_by_method')->nullable();

            $table->text('closing_notes')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestampsTz();

            $table->index(['site_id', 'opened_at']);
        });

        // Los importes de caja no pueden ser negativos.
        DB::statement('ALTER TABLE cash_sessions ADD CONSTRAINT ck_cash_sessions_opening_non_negative CHECK (opening_cents >= 0)');
        DB::statement('ALTER TABLE cash_sessions ADD CONSTRAINT ck_cash_sessions_counted_non_negative CHECK (counted_cash_cents IS NULL OR counted_cash_cents >= 0)');

        // Una única caja abierta por usuario y sede.
        DB::statement(
            "CREATE UNIQUE INDEX cash_sessions_one_open_per_user_site
             ON cash_sessions (user_id, site_id)
             WHERE status = 'open'"
        );

        // Atar el efectivo y las devoluciones a la caja del cajero. Las columnas
        // de verificación (`verified_by`, `verified_at`, `receipt_path`, …) y el
        // CHECK de estados viven en el paquete de cobros (#98), no aquí.
        Schema::table('cobros_payments', function (Blueprint $table): void {
            $table->foreignId('cash_session_id')->nullable()->after('charge_id')->constrained('cash_sessions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('cobros_payments', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('cash_session_id');
        });

        DB::statement('DROP INDEX IF EXISTS cash_sessions_one_open_per_user_site');
        Schema::dropIfExists('cash_sessions');
    }
};
