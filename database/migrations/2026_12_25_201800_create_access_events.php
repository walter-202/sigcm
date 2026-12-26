<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('access_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_user_id')->constrained('users')->restrictOnDelete();
            $table->text('actor_roles');
            $table->foreignId('site_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('patient_id')->constrained()->restrictOnDelete();
            $table->string('resource', 64);
            $table->unsignedBigInteger('record_id')->nullable();
            $table->enum('action', ['view', 'print', 'download']);
            $table->timestampTz('occurred_at')->useCurrent();
            $table->index(['patient_id', 'id']);
            $table->index(['actor_user_id', 'id']);
            $table->index(['site_id', 'id']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE FUNCTION deny_access_event_changes() RETURNS trigger LANGUAGE plpgsql AS $$
                BEGIN
                    RAISE EXCEPTION 'access_events is append-only' USING ERRCODE = '55000';
                END;
                $$;
                CREATE TRIGGER immutable_access_events
                BEFORE UPDATE OR DELETE OR TRUNCATE ON access_events
                FOR EACH STATEMENT EXECUTE FUNCTION deny_access_event_changes();
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::table('access_events')->exists()) {
            throw new LogicException('No se puede revertir una bitácora con accesos registrados.');
        }

        Schema::drop('access_events');
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION deny_access_event_changes()');
        }
    }
};
