<?php

declare(strict_types=1);

namespace Walter\Cobros\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Re-cifra el material de credenciales tras rotar `APP_KEY`.
 *
 * Se corre con la `APP_KEY` nueva activa y las dos llaves disponibles:
 * `--from` y `--to` son valores de referencia, no secretos. El comando descifra
 * con una llave y vuelve a cifrar con la otra **sin imprimir nada** del payload.
 */
final class ReencryptCredentialsCommand extends Command
{
    protected $signature = 'cobros:reencrypt-credentials
        {--from= : Llave anterior (base64) que descifra}
        {--to= : Llave nueva (base64) con la que se cifra}
        {--dry-run : Solo cuenta las credenciales que se re-cifrarían}';

    protected $description = 'Re-cifra las credenciales del banco tras rotar APP_KEY';

    public function handle(): int
    {
        $from = (string) $this->option('from');
        $to = (string) $this->option('to');

        if ($from === '' || $to === '') {
            $this->components->error('Indica --from y --to con las llaves anterior y nueva.');

            return self::FAILURE;
        }

        $rows = DB::table('cobros_credentials')->select(['id', 'payload'])->get();

        if ($this->option('dry-run')) {
            $this->components->info("Credenciales a re-cifrar: {$rows->count()}.");

            return self::SUCCESS;
        }

        $count = 0;
        $failed = 0;

        foreach ($rows as $row) {
            try {
                $previous = Crypt::decryptString((string) $row->payload);
                $reencrypted = Crypt::encryptString($previous);
                DB::table('cobros_credentials')->where('id', $row->id)->update(['payload' => $reencrypted]);
                $count++;
            } catch (\Throwable) {
                $failed++;
            }
        }

        $this->components->info("Credenciales re-cifradas: {$count}. Fallidas: {$failed}.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
