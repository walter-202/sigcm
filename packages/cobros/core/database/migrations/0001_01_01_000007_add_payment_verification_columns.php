<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Verificación de pagos manuales dentro del núcleo.
 *
 * `pending_verification` y los campos de verificación pertenecen al paquete: así
 * Baneco y cualquier banco futuro reutilizan el mismo estado y no hay parches
 * por aplicación. La migración es no destructiva (columnas nullable + CHECK).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cobros_payments', function (Blueprint $table): void {
            $table->unsignedBigInteger('registered_by')->nullable()->after('cash_session_id');
            $table->unsignedBigInteger('verified_by')->nullable()->after('registered_by');
            $table->timestampTz('verified_at')->nullable()->after('verified_by');
            $table->text('rejection_reason')->nullable()->after('verified_at');
            $table->string('receipt_path', 255)->nullable()->after('rejection_reason');
            $table->string('receipt_disk', 40)->nullable()->after('receipt_path');
        });

        // Los CHECK con nombre solo se pueden añadir en PostgreSQL; SQLite (que
        // usa la suite del paquete por defecto) no permite alterar constraints
        // de una tabla existente. La validación de negocio del núcleo no depende
        // de ellos, así que en otros drivers se omiten.
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        // El CHECK anterior (si lo hubiera de una app) se reemplaza por el del
        // paquete, que ya conoce `pending_verification`.
        DB::statement('ALTER TABLE cobros_payments DROP CONSTRAINT IF EXISTS ck_cobros_payment_status');
        DB::statement(
            "ALTER TABLE cobros_payments
             ADD CONSTRAINT ck_cobros_payment_status
             CHECK (status IN ('processing','pending_verification','completed','rejected','requires_review','cancelled'))"
        );

        // Un pago no puede tener importe cero o negativo.
        DB::statement('ALTER TABLE cobros_payments DROP CONSTRAINT IF EXISTS ck_cobros_payment_amount_positive');
        DB::statement('ALTER TABLE cobros_payments ADD CONSTRAINT ck_cobros_payment_amount_positive CHECK (amount_cents > 0)');
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE cobros_payments DROP CONSTRAINT IF EXISTS ck_cobros_payment_amount_positive');
            DB::statement('ALTER TABLE cobros_payments DROP CONSTRAINT IF EXISTS ck_cobros_payment_status');
        }

        Schema::table('cobros_payments', function (Blueprint $table): void {
            $table->dropColumn(['registered_by', 'verified_by', 'verified_at', 'rejection_reason', 'receipt_path', 'receipt_disk']);
        });
    }
};
