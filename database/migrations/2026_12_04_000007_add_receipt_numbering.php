<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Numeración de recibos robusta (F1/F3, P0-B).
 *
 * - `balance_after_cents`: saldo del cobro **después** de este pago, congelado al
 *   completarse. El recibo lo lee en vez de calcular el saldo actual (que cambia
 *   con pagos posteriores).
 * - Índice único parcial `(site_id, receipt_number)`: dos recibos de la misma sede
 *   no pueden compartir número, ni siquiera bajo concurrencia.
 * - `receipt_sequences`: contador por sede que se bloquea con `FOR UPDATE` al
 *   asignar (evita el `max(tail)+1` sin lock).
 *
 * Antes de crear el índice se renumeran los duplicados existentes de forma
 * determinista (por sede y orden de pago) para que el alta no falle.
 */
return new class extends Migration
{
    public function up(): void
    {
        $tenant = (string) config('cobros.tenant.column', 'site_id');

        Schema::table('cobros_payments', function (Blueprint $table): void {
            $table->unsignedBigInteger('balance_after_cents')->nullable()->after('received_cents');
        });

        Schema::create('receipt_sequences', function (Blueprint $table) use ($tenant): void {
            $table->id();
            $table->unsignedBigInteger($tenant)->nullable()->unique();
            $table->unsignedBigInteger('last_number')->default(0);
            $table->timestampsTz();
        });

        // Renumeración determinista de duplicados: por sede y orden de pago
        // (fecha de completado, luego id). Los pagos sin número se dejan igual.
        $duplicates = DB::table('cobros_payments')
            ->select($tenant, 'receipt_number')
            ->whereNotNull('receipt_number')
            ->groupBy($tenant, 'receipt_number')
            ->havingRaw('count(*) > 1')
            ->get();

        foreach ($duplicates as $duplicate) {
            $siteId = $duplicate->{$tenant};

            $payments = DB::table('cobros_payments')
                ->where($tenant, $siteId)
                ->whereNotNull('receipt_number')
                ->orderBy('completed_at')
                ->orderBy('id')
                ->get(['id']);

            $counter = 0;

            foreach ($payments as $payment) {
                $counter++;

                DB::table('cobros_payments')
                    ->where('id', $payment->id)
                    ->update(['receipt_number' => 'REC-'.$siteId.'-'.str_pad((string) $counter, 6, '0', STR_PAD_LEFT)]);
            }
        }

        // El contador arranca en el máximo ya emitido de cada sede.
        $sites = DB::table('cobros_payments')
            ->select($tenant)
            ->whereNotNull('receipt_number')
            ->distinct()
            ->pluck($tenant);

        foreach ($sites as $siteId) {
            $max = DB::table('cobros_payments')
                ->where($tenant, $siteId)
                ->whereNotNull('receipt_number')
                ->pluck('receipt_number')
                ->map(static function (mixed $value) use ($siteId): int {
                    $prefix = 'REC-'.$siteId.'-';
                    $tail = substr((string) $value, strlen($prefix));

                    return ctype_digit($tail) ? (int) $tail : 0;
                })
                ->max() ?? 0;

            DB::table('receipt_sequences')->insert([
                $tenant => $siteId,
                'last_number' => $max,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::statement(sprintf(
            'CREATE UNIQUE INDEX cobros_payments_receipt_number_unique
             ON cobros_payments (%s, receipt_number)
             WHERE receipt_number IS NOT NULL',
            $tenant,
        ));
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS cobros_payments_receipt_number_unique');

        Schema::dropIfExists('receipt_sequences');

        Schema::table('cobros_payments', function (Blueprint $table): void {
            $table->dropColumn('balance_after_cents');
        });
    }
};
