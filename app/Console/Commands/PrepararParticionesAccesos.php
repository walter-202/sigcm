<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class PrepararParticionesAccesos extends Command
{
    protected $signature = 'sigcm:preparar-particiones-accesos';

    protected $description = 'Prepara el mes actual y los doce siguientes de la bitácora clínica (rol de migraciones).';

    public function handle(): int
    {
        DB::transaction(static function (): void {
            DB::unprepared(<<<'SQL'
                SET LOCAL lock_timeout = '5s';
                SELECT public.prepare_access_event_month(
                    (date_trunc('month', now() AT TIME ZONE 'America/La_Paz') + n * interval '1 month')::date
                ) FROM generate_series(0, 12) n;
                SQL);
        });

        if (DB::table('access_events_default')->exists()) {
            $this->warn('Hay accesos en la partición de reserva. Revisar el calendario sin eliminar esos registros.');
        }

        return self::SUCCESS;
    }
}
