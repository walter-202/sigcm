<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\SiteFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Sede de la clínica.
 *
 * Una sola empresa con varias sedes (decisión D1): no hay tenencia de Filament.
 * Pacientes e historia clínica son compartidos; la sede segmenta la operación
 * (agenda, y en la Ola 3 cobros y caja).
 */
#[Fillable([
    'name',
    'code',
    'address',
    'phone',
    'timezone',
    'is_active',
])]
class Site extends Model
{
    /** @use HasFactory<SiteFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class, 'site_id');
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'site_user')->withTimestamps();
    }

    public function doctors(): BelongsToMany
    {
        return $this->belongsToMany(Doctor::class, 'doctor_site')->withTimestamps();
    }
}
