<?php

namespace App\Models;

use App\Enums\AppointmentStatus;
use App\Models\Scopes\SiteScope;
use App\Support\Settings\SettingsReader;
use App\Support\Sites\ClinicTimezone;
use App\Support\Sites\CurrentSite;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\AppointmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Walter\Cobros\CobrosServiceProvider;

/**
 * @property int $id
 * @property int $patient_id
 * @property int $doctor_id
 * @property int|null $service_id
 * @property int $site_id
 * @property int|null $created_by_user_id
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property AppointmentStatus $status
 * @property string|null $reason
 * @property string|null $cancellation_reason
 */
#[Fillable([
    'patient_id',
    'doctor_id',
    'service_id',
    'site_id',
    'created_by_user_id',
    'starts_at',
    'ends_at',
    'status',
    'reason',
    'cancellation_reason',
])]
class Appointment extends Model
{
    /** @use HasFactory<AppointmentFactory> */
    use HasFactory;

    /**
     * Las citas se filtran por la sede actual de la sesión (#36).
     */
    protected static function booted(): void
    {
        static::addGlobalScope(new SiteScope);

        static::updated(static function (self $appointment): void {
            if ($appointment->wasChanged('status')) {
                FollowUpPlan::syncAppointmentStatus($appointment);
            }
        });

        // Toda cita pertenece a una sede. Si quien crea no la indica, se usa la
        // sede actual de la sesión y, si el usuario solo tiene una, esa misma.
        // Con varias sedes y ninguna elegida se falla: nunca se adivina la
        // primera, porque la cita nacería en la sede —y con el precio— equivocados.
        static::creating(function (self $appointment): void {
            if ($appointment->getAttribute('site_id') !== null) {
                return;
            }

            $currentSite = app(CurrentSite::class);
            $user = Auth::user();

            $siteId = $user === null
                ? $currentSite->resolveId(null, fallbackToFirst: true) // consola y seeders
                : $currentSite->resolveId($user);

            if ($siteId === null) {
                throw new InvalidArgumentException(__('sedes.errors.site_required'));
            }

            $appointment->setAttribute('site_id', $siteId);
        });
    }

    /**
     * @return BelongsTo<Service, $this>
     */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class, 'service_id');
    }

    /**
     * @return HasOne<Charge, $this>
     */
    public function charge(): HasOne
    {
        /** @var class-string<Charge> $chargeModel */
        $chargeModel = CobrosServiceProvider::chargeModel();

        return $this->hasOne($chargeModel, 'appointment_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'status' => AppointmentStatus::class,
        ];
    }

    /**
     * Fin del bloque más la tolerancia configurada, en la zona de la clínica.
     *
     * La tolerancia se lee de los ajustes de agenda (#35), no de `config`, para
     * que el cambio en «Configuración → Agenda» aplique de inmediato.
     */
    public function expiryThreshold(): CarbonImmutable
    {
        // La zona sale de ClinicTimezone: hoy es La Paz para todas las sedes, y ese
        // es el punto único a cambiar cuando alguna sede use otra zona.
        $timezone = app(ClinicTimezone::class)->forCurrentSite();
        $graceMinutes = app(SettingsReader::class)->expiryGraceMinutes();

        return CarbonImmutable::instance($this->endMoment())
            ->setTimezone($timezone)
            ->addMinutes($graceMinutes);
    }

    /**
     * Una cita sigue activa si está dentro del flujo y no superó la tolerancia.
     */
    public function isPastTolerance(?CarbonInterface $moment = null): bool
    {
        $moment ??= app(ClinicTimezone::class)->now();

        return $this->currentStatus()->isActive() && $moment->greaterThan($this->expiryThreshold());
    }

    public function isExpired(): bool
    {
        return $this->currentStatus() === AppointmentStatus::Expired;
    }

    public function currentStatus(): AppointmentStatus
    {
        $status = $this->getAttribute('status');

        return $status instanceof AppointmentStatus ? $status : AppointmentStatus::from((string) $status);
    }

    public function startMoment(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->getAttribute('starts_at'));
    }

    public function endMoment(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->getAttribute('ends_at'));
    }

    public function siteIdentifier(): int
    {
        return (int) $this->getAttribute('site_id');
    }

    public function patientIdentifier(): int
    {
        return (int) $this->getAttribute('patient_id');
    }

    /**
     * Motivo de cancelación conservado en la cita.
     */
    public function cancellationReason(): ?string
    {
        $reason = $this->getAttribute('cancellation_reason');

        return $reason === null ? null : (string) $reason;
    }

    /**
     * @return BelongsTo<Patient, $this>
     */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class, 'patient_id');
    }

    /**
     * @return BelongsTo<Doctor, $this>
     */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class, 'doctor_id');
    }

    /**
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class, 'site_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * @return HasMany<AppointmentReschedule, $this>
     */
    public function reschedules(): HasMany
    {
        return $this->hasMany(AppointmentReschedule::class, 'appointment_id');
    }

    /**
     * @return HasOne<MedicalConsultation, $this>
     */
    public function medicalConsultation(): HasOne
    {
        return $this->hasOne(MedicalConsultation::class, 'appointment_id');
    }

    /**
     * @return HasMany<FollowUpPlan, $this>
     */
    public function followUpPlans(): HasMany
    {
        return $this->hasMany(FollowUpPlan::class, 'appointment_id');
    }
}
