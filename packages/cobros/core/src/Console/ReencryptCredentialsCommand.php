<?php

declare(strict_types=1);

namespace Walter\Cobros\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;
use Walter\Cobros\Support\CredentialCipher;
use Walter\Cobros\Support\Redactor;

/**
 * Re-cifra el material de credenciales tras rotar `APP_KEY`.
 *
 * Descifra con la llave anterior (`--from` o `APP_PREVIOUS_KEYS`) y cifra con
 * la nueva (`--to` o la `APP_KEY` activa). No imprime nada del payload: solo
 * conteos.
 */
final class ReencryptCredentialsCommand extends Command
{
    protected $signature = 'cobros:reencrypt-credentials
        {--from= : Llave anterior (base64) que descifra; si se omite, usa APP_PREVIOUS_KEYS}
        {--to= : Llave nueva (base64); si se omite, usa la APP_KEY activa}
        {--dry-run : Solo cuenta las credenciales que se re-cifrarían}';

    protected $description = 'Re-cifra las credenciales del banco tras rotar APP_KEY';

    public function handle(): int
    {
        $from = $this->option('from');
        $from = is_string($from) && $from !== '' ? $from : null;

        $to = $this->option('to');
        $to = is_string($to) && $to !== '' ? $to : CredentialCipher::activeKey();

        $rows = DB::table('cobros_credentials')->select(['id', 'payload'])->get();

        if ($this->option('dry-run')) {
            $this->components->info("Credenciales a re-cifrar: {$rows->count()}.");

            return self::SUCCESS;
        }

        $count = 0;
        $failed = 0;

        foreach ($rows as $row) {
            try {
                [$plain] = CredentialCipher::decryptWith($row->payload, $from);
                $reencrypted = CredentialCipher::encryptWith($plain, $to);

                DB::table('cobros_credentials')->where('id', $row->id)->update(['payload' => $reencrypted]);
                $count++;
            } catch (Throwable $exception) {
                $this->components->warn(sprintf(
                    'Credencial #%s no se pudo re-cifrar: %s',
                    (string) $row->id,
                    Redactor::value($exception->getMessage()),
                ));
                $failed++;
            }
        }

        $this->components->info("Credenciales re-cifradas: {$count}. Fallidas: {$failed}.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
