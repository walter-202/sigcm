<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $code
 * @property string $title
 * @property int $version
 * @property string $consent_type
 * @property bool $is_active
 * @property string $body
 */
#[Fillable(['code', 'title', 'version', 'body', 'consent_type', 'is_active'])]
class ConsentTemplate extends Model
{
    public const TYPES = ['procedimiento', 'rechazo', 'informacion', 'tratamiento_datos'];

    public const UPDATED_AT = null;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'version' => 'integer'];
    }

    /** @return HasMany<PatientConsent, $this> */
    public function consents(): HasMany
    {
        return $this->hasMany(PatientConsent::class);
    }
}
