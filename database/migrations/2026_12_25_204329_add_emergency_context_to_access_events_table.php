<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('access_events', function (Blueprint $table): void {
            $table->ipAddress('ip_address')->nullable();
            $table->string('user_agent')->nullable();
            $table->boolean('emergency')->default(false);
            $table->string('reason', 500)->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->index('occurred_at');
        });

        DB::statement("ALTER TABLE access_events DROP CONSTRAINT access_events_action_check,
            ADD CONSTRAINT access_events_action_check CHECK (action IN ('view','print','download','export','grant')),
            ADD CONSTRAINT access_events_emergency_check CHECK (
                (emergency AND action IN ('grant','view') AND site_id IS NOT NULL AND expires_at IS NOT NULL
                    AND reason IS NOT NULL AND length(trim(reason)) >= 20)
                OR (NOT emergency AND action <> 'grant' AND reason IS NULL AND expires_at IS NULL)
            )");
        Permission::findOrCreate('break_glass', 'web');
    }

    public function down(): void
    {
        if (DB::table('access_events')->whereNotNull('ip_address')->orWhereNotNull('user_agent')
            ->orWhere('emergency', true)->orWhere('action', 'export')->exists()) {
            throw new LogicException('No se pueden descartar datos de una bitácora de accesos.');
        }
        DB::statement("ALTER TABLE access_events DROP CONSTRAINT access_events_action_check,
            DROP CONSTRAINT access_events_emergency_check,
            ADD CONSTRAINT access_events_action_check CHECK (action IN ('view','print','download'))");
        Schema::table('access_events', function (Blueprint $table): void {
            $table->dropIndex(['occurred_at']);
            $table->dropColumn(['ip_address', 'user_agent', 'emergency', 'reason', 'expires_at']);
        });
        Permission::where('guard_name', 'web')->where('name', 'break_glass')->first()?->delete();
    }
};
