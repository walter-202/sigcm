<?php

declare(strict_types=1);

namespace Walter\Cobros\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Walter\Cobros\Models\Concerns\HasCobrosTenant;
use Walter\Cobros\Support\Redactor;

/**
 * Credenciales de un driver por sede y ambiente.
 *
 * `payload` se guarda con el cast `encrypted:array` (APP_KEY) y se oculta en
 * cualquier serialización: no hay ruta ni campo que lo devuelva.
 */
class Credential extends Model
{
    use HasCobrosTenant;

    protected $table = 'cobros_credentials';

    protected $guarded = ['id'];

    /**
     * Nunca se expone, ni siquiera con `toArray()`.
     *
     * @var list<string>
     */
    protected $hidden = ['payload'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'encrypted:array',
            'public_config' => 'array',
            'rotated_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return HasMany<CredentialAudit, $this>
     */
    public function audits(): HasMany
    {
        return $this->hasMany(CredentialAudit::class, 'credential_id');
    }

    /**
     * Huella del material público de la credencial.
     *
     * Se calcula con el certificado público o, si no hay, con el usuario y la
     * máscara de la cuenta. Nunca incluye contraseñas ni llaves privadas.
     */
    public function computeFingerprint(): string
    {
        /** @var array<string, mixed> $payload */
        $payload = (array) $this->getAttribute('payload');
        /** @var array<string, mixed> $public */
        $public = (array) $this->getAttribute('public_config');

        $material = (string) ($payload['public_certificate'] ?? '');
        $material .= '|'.(string) ($public['base_url'] ?? '');
        $material .= '|'.Redactor::account((string) ($public['account_masked'] ?? ''));
        $material .= '|'.(string) ($payload['username'] ?? '');

        return Redactor::fingerprint($material);
    }
}
