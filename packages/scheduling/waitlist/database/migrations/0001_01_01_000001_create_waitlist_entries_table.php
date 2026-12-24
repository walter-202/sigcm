<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('waitlist_entries')) {
            return;
        }

        $tenantColumn = (string) config('waitlist.tenant.column', 'site_id');

        Schema::create('waitlist_entries', function (Blueprint $table) use ($tenantColumn): void {
            $table->id();
            $table->unsignedBigInteger($tenantColumn)->nullable();
            $table->string('resource_key', 120);
            $table->timestampTz('slot_starts_at');
            $table->timestampTz('slot_ends_at');
            $table->string('subscriber_type', 120);
            $table->unsignedBigInteger('subscriber_id');
            $table->string('status', 24)->default('waiting');
            $table->smallInteger('priority')->default(0);
            $table->timestampTz('offered_at')->nullable();
            $table->timestampTz('offer_expires_at')->nullable();
            $table->timestampTz('booked_at')->nullable();
            $table->string('booked_reference', 120)->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->json('metadata')->nullable();
            $table->timestampsTz();

            $table->index([$tenantColumn, 'resource_key', 'slot_starts_at', 'status'], 'waitlist_slot_status_idx');
            $table->index(['subscriber_type', 'subscriber_id', 'status'], 'waitlist_subscriber_status_idx');
            $table->index(['status', 'offer_expires_at'], 'waitlist_offer_expiry_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('waitlist_entries');
    }
};
