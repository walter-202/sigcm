<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('whatsapp_credentials')) {
            return;
        }

        $tenantColumn = (string) config('whatsapp.tenant.column', 'site_id');

        Schema::create('whatsapp_credentials', function (Blueprint $table) use ($tenantColumn): void {
            $table->id();
            $table->unsignedBigInteger($tenantColumn)->nullable()->unique();
            $table->string('phone_number_id', 64);
            $table->text('payload');
            $table->string('graph_base_url', 255)->default('https://graph.facebook.com');
            $table->string('graph_version', 16)->default('21.0');
            $table->string('default_template_name', 120)->nullable();
            $table->string('default_template_language', 16)->default('es');
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_credentials');
    }
};
