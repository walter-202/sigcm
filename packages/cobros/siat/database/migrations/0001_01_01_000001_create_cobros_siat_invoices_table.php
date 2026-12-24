<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cobros_siat_invoices')) {
            return;
        }

        $tenantColumn = (string) config('cobros.tenant.column', 'site_id');

        Schema::create('cobros_siat_invoices', function (Blueprint $table) use ($tenantColumn): void {
            $table->id();
            $table->unsignedBigInteger($tenantColumn)->nullable()->index();
            $table->foreignId('charge_id')->constrained('cobros_charges')->restrictOnDelete();
            $table->unsignedSmallInteger('sector_code')->default(1);
            $table->unsignedInteger('invoice_number');
            $table->string('cuf', 120)->unique();
            $table->string('cufd', 120);
            $table->string('codigo_recepcion', 80)->nullable();
            $table->unsignedInteger('codigo_estado')->nullable();
            $table->string('status', 32)->default('pending');
            $table->timestampTz('issued_at');
            $table->unsignedBigInteger('amount_cents');
            $table->string('currency', 3)->default('BOB');
            $table->string('buyer_document', 32);
            $table->string('buyer_complement', 12)->nullable();
            $table->string('buyer_name', 160);
            $table->string('xml_sha256', 64);
            $table->string('xml_disk', 64)->nullable();
            $table->string('xml_path', 255)->nullable();
            $table->text('error_message')->nullable();
            $table->unsignedBigInteger('emitted_by')->nullable();
            $table->json('metadata')->nullable();
            $table->timestampsTz();

            $table->unique([$tenantColumn, 'invoice_number'], 'cobros_siat_tenant_number_unique');
            $table->index(['charge_id', 'status'], 'cobros_siat_charge_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cobros_siat_invoices');
    }
};
