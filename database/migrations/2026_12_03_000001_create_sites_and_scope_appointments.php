<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Multisede (issue #36): una sola empresa con varias sedes.
     *
     * Crea `sites` con su sede inicial, los pivotes `site_user` y `doctor_site`,
     * y agrega `site_id` a `appointments` rellenando las filas existentes con la
     * sede inicial antes de hacerlo NOT NULL.
     *
     * No es multi-tenant: hay un solo panel y un solo conjunto de pacientes e
     * historia clínica; la sede solo segmenta la operación.
     *
     * Cobros, pagos y caja todavía no existen: la Ola 3 los nace ya con `site_id`.
     */
    public function up(): void
    {
        if (Schema::hasTable('sites')) {
            return;
        }

        Schema::create('sites', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('code', 20)->unique();
            $table->string('address', 200)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('timezone', 64)->default('America/La_Paz');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $now = now();

        $centralId = DB::table('sites')->insertGetId([
            'name' => 'Sede Central',
            'code' => 'CENTRAL',
            'timezone' => 'America/La_Paz',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        Schema::create('site_user', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_id')->constrained('sites')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['site_id', 'user_id']);
        });

        Schema::create('doctor_site', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_id')->constrained('sites')->restrictOnDelete();
            $table->foreignId('doctor_id')->constrained('doctors')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['site_id', 'doctor_id']);
        });

        // Toda la operación existente pertenece a la sede inicial.
        Schema::table('appointments', function (Blueprint $table): void {
            $table->foreignId('site_id')->nullable()->after('doctor_id')
                ->constrained('sites')->restrictOnDelete();
        });

        DB::table('appointments')->update(['site_id' => $centralId]);

        Schema::table('appointments', function (Blueprint $table): void {
            $table->foreignId('site_id')->nullable(false)->change();
        });

        // Toda cita nueva hereda la sede inicial si no se indica otra. Esto cubre
        // también las inserciones directas por SQL (seeders y pruebas), no solo
        // las que pasan por el modelo.
        DB::statement('ALTER TABLE appointments ALTER COLUMN site_id SET DEFAULT '.$centralId);

        // El personal y los médicos ya existentes trabajan en la sede inicial.
        DB::table('users')->orderBy('id')->each(function (object $user) use ($centralId, $now): void {
            DB::table('site_user')->insert([
                'site_id' => $centralId,
                'user_id' => $user->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });

        DB::table('doctors')->orderBy('id')->each(function (object $doctor) use ($centralId, $now): void {
            DB::table('doctor_site')->insert([
                'site_id' => $centralId,
                'doctor_id' => $doctor->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });
    }

    /**
     * Reversible: quita la segmentación por sede sin borrar la operación.
     */
    public function down(): void
    {
        if (! Schema::hasTable('sites')) {
            return;
        }

        Schema::table('appointments', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('site_id');
        });

        Schema::dropIfExists('doctor_site');
        Schema::dropIfExists('site_user');
        Schema::dropIfExists('sites');
    }
};
