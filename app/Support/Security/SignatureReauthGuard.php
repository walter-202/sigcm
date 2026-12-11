<?php

declare(strict_types=1);

namespace App\Support\Security;

use App\Models\User;
use App\Support\Settings\SettingsReader;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;

/**
 * Controla la reautenticación configurable por contraseña al firmar consultas (#25).
 */
final class SignatureReauthGuard
{
    public const string SESSION_KEY = 'sigcm.signature_reauth_at';

    public static function requiresPassword(): bool
    {
        $settings = app(SettingsReader::class);

        if (! $settings->requirePasswordOnSign()) {
            return false;
        }

        $graceMinutes = $settings->signaturePasswordGraceMinutes();

        if ($graceMinutes > 0) {
            $confirmedAt = session(self::SESSION_KEY);

            if (is_int($confirmedAt) && (now()->timestamp - $confirmedAt) < ($graceMinutes * 60)) {
                return false;
            }
        }

        return true;
    }

    public static function markConfirmed(): void
    {
        session([self::SESSION_KEY => now()->timestamp]);
    }

    public static function forget(): void
    {
        session()->forget(self::SESSION_KEY);
    }

    /**
     * Verifica la contraseña del actor si la configuración vigente lo exige.
     *
     * @throws InvalidArgumentException
     */
    public static function assertPasswordIfRequired(User $actor, ?string $password): void
    {
        if (! self::requiresPassword()) {
            return;
        }

        if ($password === null || trim($password) === '' || ! Hash::check($password, (string) $actor->getAuthPassword())) {
            throw new InvalidArgumentException((string) __('sigcm.consultation.errors.invalid_sign_password'));
        }

        self::markConfirmed();
    }
}
