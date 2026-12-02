<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ajustes administrables de la clínica (hoy: horario de atención).
     *
     * Tabla mínima key/value en JSONB. Cuando entre `spatie/laravel-settings` con
     * el carril de `booking-slots`, los datos se migran a un Settings de dominio
     * y esta tabla puede retirarse: la validación de agenda depende de
     * `ClinicHoursProvider`, no de la tabla.
     */
    public function up(): void
    {
        if (Schema::hasTable('clinic_settings')) {
            return;
        }

        Schema::create('clinic_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 100)->unique();
            $table->jsonb('value');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_settings');
    }
};
