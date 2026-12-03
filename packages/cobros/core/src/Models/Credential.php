<?php

declare(strict_types=1);

namespace Walter\Cobros\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Walter\Cobros\Models\Concerns\AuditsCredentials;
use Walter\Cobros\Models\Concerns\HasCobrosTenant;
use Walter\Cobros\Support\Redactor;

/**
 * Credenciales de un driver por sede y ambiente.
 *
 * `payload` se guarda con el cast `encrypted:array` (APP_KEY) y se oculta en
 * cualquier serialización: no hay ruta ni campo que lo devuelva. Cada alta,
 * rotación y borrado deja una fila en `cobros_credential_audits` sin secretos.
 */
class Credential extends Model
{
    use AuditsCredentials;
    use HasCobrosTenant;

    protected $table = 'cobros_credentials';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'driver',
        'environment',
        'payload',
        'public_config',
        'fingerprint',
        'rotated_at',
        'updated_by',
        'is_active',
    ];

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

        return self::fingerprintFor($payload, $public);
    }

    /**
     * Huella del estado guardado antes de un cambio pendiente.
     *
     * `getOriginal()` devuelve el payload tal como está en la base, así que se
     * decodifica explícitamente para recalcular la huella pública.
     */
    public function fingerprintFromOriginal(): ?string
    {
        $payload = $this->getOriginal('payload');
        $public = $this->getOriginal('public_config');

        if ($payload === null) {
            return null;
        }

        return self::fingerprintFor(
            is_array($payload) ? $payload : $this->decodeJson($payload),
            is_array($public) ? $public : $this->decodeJson($public),
        );
    }

    /**
     * Huella del material público: certificado público, URL y máscara de cuenta.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $public
     */
    public static function fingerprintFor(array $payload, array $public): string
    {
        $material = (string) ($payload['public_certificate'] ?? '');
        $material .= '|'.(string) ($public['base_url'] ?? '');
        $material .= '|'.Redactor::account((string) ($public['account_masked'] ?? ''));
        $material .= '|'.(string) ($payload['username'] ?? '');

        return Redactor::fingerprint($material);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJson(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        $decoded = json_decode((string) $value, true);

        return is_array($decoded) ? $decoded : [];
    }
}
