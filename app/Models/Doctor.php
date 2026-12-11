<?php

namespace App\Models;

use Database\Factories\DoctorFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int|null $user_id
 * @property string $first_names
 * @property string $last_names
 * @property string $professional_license
 * @property string|null $specialty
 * @property bool $is_active
 * @property-read string $full_name
 */
#[Fillable([
    'user_id',
    'first_names',
    'last_names',
    'professional_license',
    'specialty',
    'is_active',
])]
class Doctor extends Model
{
    /** @use HasFactory<DoctorFactory> */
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

    /**
     * Nombre completo del profesional médico.
     */
    protected function fullName(): Attribute
    {
        return Attribute::make(
            get: fn (): string => trim("{$this->first_names} {$this->last_names}"),
        );
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Nombre completo para etiquetas de selección.
     */
    public function fullNameLabel(): string
    {
        return trim($this->getAttribute('first_names').' '.$this->getAttribute('last_names'));
    }

    /**
     * Sedes donde este médico atiende (#36).
     *
     * @return BelongsToMany<Site, $this>
     */
    public function sites(): BelongsToMany
    {
        return $this->belongsToMany(Site::class, 'doctor_site')->withTimestamps();
    }

    /**
     * Un médico recién creado atiende por defecto en la sede inicial, para que la
     * agenda nunca quede con un profesional sin sede.
     */
    protected static function booted(): void
    {
        static::created(function (self $doctor): void {
            if ($doctor->sites()->exists()) {
                return;
            }

            $siteId = Site::query()->orderBy('id')->value('id');

            if ($siteId !== null) {
                $doctor->sites()->attach($siteId);
            }
        });
    }

    /**
     * @return HasMany<Appointment, $this>
     */
    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class, 'doctor_id');
    }

    /**
     * @return HasMany<MedicalConsultation, $this>
     */
    public function medicalConsultations(): HasMany
    {
        return $this->hasMany(MedicalConsultation::class, 'doctor_id');
    }
}
