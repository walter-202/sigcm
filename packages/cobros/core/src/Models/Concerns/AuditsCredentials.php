<?php

declare(strict_types=1);

namespace Walter\Cobros\Models\Concerns;

use Walter\Cobros\Models\Credential;
use Walter\Cobros\Models\CredentialAudit;

/**
 * Deja rastro automático de cada alta, rotación y borrado de credenciales.
 *
 * Se engancha a los eventos del modelo para que ningún flujo pueda olvidarse:
 * API, comando o prueba. Nunca registra el payload, solo las huellas del
 * material público y el actor/lugar del cambio.
 */
trait AuditsCredentials
{
    /**
     * Huella del material público antes de aplicar el cambio pendiente.
     */
    private ?string $cobrosPreviousFingerprint = null;

    protected static function bootAuditsCredentials(): void
    {
        static::created(function (Credential $credential): void {
            $credential->writeCredentialAudit(
                CredentialAudit::ACTION_CREATED,
                null,
                $credential->computeFingerprint(),
            );
        });

        static::updating(function (Credential $credential): void {
            $changed = array_keys($credential->getDirty());

            // Solo cuenta como rotación si cambió el payload o la configuración
            // pública; un cambio de `is_active` no es una rotación.
            if (array_intersect($changed, ['payload', 'public_config']) === []) {
                return;
            }

            $credential->cobrosPreviousFingerprint = $credential->fingerprintFromOriginal();
        });

        static::updated(function (Credential $credential): void {
            if ($credential->cobrosPreviousFingerprint === null) {
                return;
            }

            $credential->writeCredentialAudit(
                CredentialAudit::ACTION_ROTATED,
                $credential->cobrosPreviousFingerprint,
                $credential->computeFingerprint(),
            );

            $credential->cobrosPreviousFingerprint = null;
        });

        static::deleting(function (Credential $credential): void {
            $credential->writeCredentialAudit(
                CredentialAudit::ACTION_CLEARED,
                $credential->computeFingerprint(),
                null,
            );
        });
    }

    /**
     * Escribe la fila de auditoría con actor e IP del contexto actual.
     */
    private function writeCredentialAudit(string $action, ?string $previous, ?string $new): void
    {
        CredentialAudit::query()->create([
            'credential_id' => $this->getKey(),
            'driver' => (string) $this->getAttribute('driver'),
            'action' => $action,
            'actor_id' => auth()->id(),
            'ip' => request()->ip(),
            'previous_fingerprint' => $previous,
            'new_fingerprint' => $new,
        ]);
    }
}
