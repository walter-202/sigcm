<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cableado del cobro con la cita (#38, FIN-02).
 *
 * El core de cobros (`cobros_charges`) ya existe; aquí se añade lo que es de la
 * aplicación: el vínculo con la cita, el precio de servicio congelado y el
 * estado de cobro que ven las pantallas. Las columnas son nullable para las
 * bases que ya tienen cobros creados por la tanda 1.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appointments', function (Blueprint $table): void {
            $table->foreignId('service_id')->nullable()->after('doctor_id')->constrained('services')->restrictOnDelete();
        });

        Schema::table('cobros_charges', function (Blueprint $table): void {
            $table->foreignId('appointment_id')->nullable()->unique()->after('site_id')->constrained('appointments')->restrictOnDelete();
            $table->foreignId('service_id')->nullable()->after('appointment_id')->constrained('services')->restrictOnDelete();
            $table->foreignId('service_price_id')->nullable()->after('service_id')->constrained('service_prices')->restrictOnDelete();

            // Precio congelado del servicio al momento de crear el cobro. Aunque
            // el catálogo cambie después, el cobro conserva lo pactado.
            $table->decimal('frozen_price', 12, 2)->nullable()->after('amount_cents');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();

            // Pendiente de devolución cuando la cita se cancela con pagos (#38).
            $table->timestampTz('refund_pending_at')->nullable();
            $table->unsignedBigInteger('refund_pending_cents')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('cobros_charges', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('appointment_id');
            $table->dropConstrainedForeignId('service_id');
            $table->dropConstrainedForeignId('service_price_id');
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn(['frozen_price', 'refund_pending_at', 'refund_pending_cents']);
        });

        Schema::table('appointments', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('service_id');
        });
    }
};
