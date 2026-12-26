<?php

declare(strict_types=1);

namespace App\Actions\Appointments;

use App\Models\Appointment;
use App\Models\Patient;
use App\Models\User;
use App\Policies\AppointmentPolicy;
use App\Support\Appointments\AppointmentSchedulePolicy;
use App\Support\Sites\CurrentSite;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Walter\Waitlist\Contracts\SlotAvailabilityChecker;
use Walter\Waitlist\Data\WaitlistJoinRequest;
use Walter\Waitlist\Enums\WaitlistStatus;
use Walter\Waitlist\Exceptions\WaitlistException;
use Walter\Waitlist\Models\WaitlistEntry;
use Walter\Waitlist\Services\WaitlistService;

final readonly class ListaDeEspera
{
    public function __construct(
        private CurrentSite $sites,
        private WaitlistService $queue,
        private SlotAvailabilityChecker $availability,
    ) {}

    public static function autorizado(User $user): bool
    {
        return $user->is_active && $user->can('View:RecepcionHoy')
            && $user->can('create', Appointment::class)
            && $user->can('viewAny', Patient::class)
            && ! AppointmentPolicy::isDoctor($user);
    }

    public function sede(mixed $user): ?int
    {
        if (! $user instanceof User || ! self::autorizado($user)) {
            return null;
        }

        $siteId = $this->sites->resolveId($user);

        return $siteId !== null && $this->sites->availableFor($user)->contains('id', $siteId) ? $siteId : null;
    }

    public function puedeInscribir(mixed $user, Appointment $appointment): bool
    {
        return $user instanceof User && $appointment->status->isActive() && $appointment->starts_at->isFuture()
            && $this->sede($user) === $appointment->site_id && $user->can('view', $appointment);
    }

    public function inscribir(User $user, Appointment $appointment, int $patientId): WaitlistEntry
    {
        return DB::transaction(function () use ($user, $appointment, $patientId): WaitlistEntry {
            // Serializa las altas con otra inscripción, la cancelación y la reprogramación.
            $current = Appointment::query()->lockForUpdate()->findOrFail($appointment->id);
            abort_unless($this->puedeInscribir($user, $current), 403);
            if ($current->starts_at->ne($appointment->starts_at) || $current->ends_at->ne($appointment->ends_at)
                || $current->doctor_id !== $appointment->doctor_id) {
                throw new InvalidArgumentException(__('espera.changed'));
            }

            if (! Patient::query()->whereKey($patientId)->where('is_active', true)->exists()) {
                throw new InvalidArgumentException(__('sigcm.schedule.errors.patient_inactive'));
            }

            AppointmentSchedulePolicy::for()->assertPatientHasNoOverlap($patientId, $current->starts_at, $current->ends_at);

            return $this->queue->join(new WaitlistJoinRequest(
                tenantId: $current->site_id,
                resourceKey: 'doctor:'.$current->doctor_id,
                startsAt: $current->starts_at,
                endsAt: $current->ends_at,
                subscriberType: 'patient',
                subscriberId: $patientId,
                createdBy: $user->id,
                rejectIfAvailable: true,
            ));
        });
    }

    public function liberar(Appointment $appointment, CarbonInterface $start, CarbonInterface $end): void
    {
        $this->queue->reconcileSlot($appointment->site_id, 'doctor:'.$appointment->doctor_id, $start, $end);
    }

    /** Se invoca al iniciar la transacción que guarda cita, cobro y oferta. */
    public function bloquearOferta(mixed $user, int $id): WaitlistEntry
    {
        $site = $this->sede($user);
        $entry = $site === null ? null : WaitlistEntry::query()
            ->where('site_id', $site)->where('subscriber_type', 'patient')
            ->where('status', WaitlistStatus::Offered)->lockForUpdate()->find($id);

        // Volver a leer el reloj después de esperar el bloqueo.
        if (! $entry || ! $entry->offer_expires_at?->isFuture()
            || ! $this->availability->isAvailable($site, $entry->resource_key, $entry->slot_starts_at, $entry->slot_ends_at)
            || ! Patient::query()->whereKey($entry->subscriber_id)->where('is_active', true)->exists()) {
            throw new WaitlistException(__('espera.changed'));
        }

        return $entry;
    }

    public function reservar(Appointment $appointment, ?WaitlistEntry $offer = null): void
    {
        $key = 'doctor:'.$appointment->doctor_id;
        if ($offer && (! $offer->offer_expires_at?->isFuture() || $offer->tenantId() !== $appointment->site_id
            || $offer->resource_key !== $key || $offer->subscriber_id !== $appointment->patient_id
            || $offer->slot_starts_at->ne($appointment->starts_at) || $offer->slot_ends_at->ne($appointment->ends_at))) {
            throw new WaitlistException(__('espera.changed'));
        }
        if (! $offer && ! WaitlistEntry::query()->forSlot($appointment->site_id, $key, $appointment->starts_at)->active()->exists()) {
            return;
        }

        $booked = $this->queue->markBooked($appointment->site_id, $key, $appointment->starts_at, $appointment->ends_at,
            'patient', $appointment->patient_id, (string) $appointment->id);

        if ($offer && ! $offer->is($booked)) {
            throw new WaitlistException(__('espera.changed'));
        }
    }

    /** @return array<string, int|string> */
    public function datosOferta(mixed $user, int $id): array
    {
        $site = $this->sede($user);
        abort_if($site === null, 403);
        $entry = WaitlistEntry::query()->where('site_id', $site)->where('subscriber_type', 'patient')
            ->where('status', WaitlistStatus::Offered)->where('offer_expires_at', '>', now())->findOrFail($id);
        abort_unless($this->availability->isAvailable($site, $entry->resource_key, $entry->slot_starts_at, $entry->slot_ends_at)
            && Patient::query()->whereKey($entry->subscriber_id)->where('is_active', true)->exists(), 409, __('espera.changed'));

        return [
            'site_id' => $site,
            'doctor_id' => (int) substr($entry->resource_key, strlen('doctor:')),
            'patient_id' => $entry->subscriber_id,
            'starts_at' => $entry->slot_starts_at->toDateTimeString(),
            'ends_at' => $entry->slot_ends_at->toDateTimeString(),
        ];
    }
}
