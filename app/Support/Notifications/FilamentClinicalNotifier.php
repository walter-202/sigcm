<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Actions\Appointments\ListaDeEspera;
use App\Contracts\ClinicalNotifier;
use App\Filament\Resources\Appointments\AppointmentResource;
use App\Filament\Resources\MedicalConsultations\MedicalConsultationResource;
use App\Models\Appointment;
use App\Models\ClinicalOrder;
use App\Models\DiagnosticReport;
use App\Models\Doctor;
use App\Models\MedicalConsultation;
use App\Models\Site;
use App\Models\User;
use App\Notifications\UnsignedDraftReminder;
use App\Support\Settings\SettingsReader;
use App\Support\Sites\ClinicTimezone;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;
use Walter\Waitlist\Events\WaitlistSlotOffered;
use Walter\Waitlist\Filament\Resources\WaitlistEntries\WaitlistEntryResource;

/**
 * Despacha notificaciones internas en la campana de Filament (`database`) (#29).
 *
 * Reglas de seguridad y privacidad:
 * - Respeta el canal global y los interruptores por evento en `NotificationSettings`.
 * - Incluye siempre una acción «Ver» apuntando al recurso en el panel `admin`.
 * - Nunca expone datos clínicos sensibles (diagnósticos, alergias, motivos, resultados)
 *   en el título ni en el cuerpo del aviso.
 */
final class FilamentClinicalNotifier implements ClinicalNotifier
{
    public function __construct(
        private readonly SettingsReader $settings,
        private readonly ClinicTimezone $timezones,
    ) {}

    public function patientCheckedIn(Appointment $appointment, ?int $actorUserId = null): void
    {
        if (! $this->isDatabaseActive() || ! $this->settings->notifyPatientCheckedIn()) {
            return;
        }

        $doctorUser = $this->activeDoctorUserForAppointment($appointment, excludeUserId: $actorUserId);

        if (! $doctorUser instanceof User) {
            return;
        }

        $this->message(
            title: (string) __('sigcm.notifications.patient_checked_in.title'),
            body: (string) __('sigcm.notifications.patient_checked_in.body', [
                'id' => $appointment->getKey(),
                'time' => $this->formatMoment($appointment->starts_at, $this->siteIdOf($appointment)),
            ]),
            icon: 'heroicon-o-check-badge',
            iconColor: 'primary',
            url: AppointmentResource::getUrl('view', ['record' => $appointment->getKey()], panel: 'admin'),
        )->sendToDatabase([$doctorUser]);
    }

    public function appointmentCreated(Appointment $appointment, ?int $actorUserId = null): void
    {
        if (! $this->isDatabaseActive() || ! $this->settings->notifyAppointmentTodayTomorrowChanged()) {
            return;
        }

        $siteId = $this->siteIdOf($appointment);

        if (! $this->isTodayOrTomorrow($appointment->starts_at, $siteId)) {
            return;
        }

        $doctorUser = $this->activeDoctorUserForAppointment($appointment, excludeUserId: $actorUserId);

        if (! $doctorUser instanceof User) {
            return;
        }

        $this->message(
            title: (string) __('sigcm.notifications.appointment_created.title'),
            body: (string) __('sigcm.notifications.appointment_created.body', [
                'id' => $appointment->getKey(),
                'time' => $this->formatMoment($appointment->starts_at, $siteId),
            ]),
            icon: 'heroicon-o-calendar-days',
            iconColor: 'info',
            url: AppointmentResource::getUrl('view', ['record' => $appointment->getKey()], panel: 'admin'),
        )->sendToDatabase([$doctorUser]);
    }

    public function appointmentRescheduled(
        Appointment $appointment,
        CarbonInterface $previousStart,
        ?int $actorUserId = null,
    ): void {
        if (! $this->isDatabaseActive() || ! $this->settings->notifyAppointmentTodayTomorrowChanged()) {
            return;
        }

        $siteId = $this->siteIdOf($appointment);

        if (! $this->isTodayOrTomorrow($previousStart, $siteId) && ! $this->isTodayOrTomorrow($appointment->starts_at, $siteId)) {
            return;
        }

        $doctorUser = $this->activeDoctorUserForAppointment($appointment, excludeUserId: $actorUserId);

        if (! $doctorUser instanceof User) {
            return;
        }

        $this->message(
            title: (string) __('sigcm.notifications.appointment_rescheduled.title'),
            body: (string) __('sigcm.notifications.appointment_rescheduled.body', [
                'id' => $appointment->getKey(),
                'previous' => $this->formatMoment($previousStart, $siteId),
                'new' => $this->formatMoment($appointment->starts_at, $siteId),
            ]),
            icon: 'heroicon-o-arrow-path',
            iconColor: 'warning',
            url: AppointmentResource::getUrl('view', ['record' => $appointment->getKey()], panel: 'admin'),
        )->sendToDatabase([$doctorUser]);
    }

    public function appointmentCancelled(Appointment $appointment, ?int $actorUserId = null): void
    {
        if (
            ! $this->isDatabaseActive()
            || ! $this->settings->notifyAppointmentTodayTomorrowChanged()
            || ! $this->settings->notifyAppointmentCancelled()
        ) {
            return;
        }

        $siteId = $this->siteIdOf($appointment);

        if (! $this->isTodayOrTomorrow($appointment->starts_at, $siteId)) {
            return;
        }

        $doctorUser = $this->activeDoctorUserForAppointment($appointment, excludeUserId: $actorUserId);

        if (! $doctorUser instanceof User) {
            return;
        }

        $this->message(
            title: (string) __('sigcm.notifications.appointment_cancelled.title'),
            body: (string) __('sigcm.notifications.appointment_cancelled.body', [
                'id' => $appointment->getKey(),
                'time' => $this->formatMoment($appointment->starts_at, $siteId),
            ]),
            icon: 'heroicon-o-x-circle',
            iconColor: 'danger',
            url: AppointmentResource::getUrl('view', ['record' => $appointment->getKey()], panel: 'admin'),
        )->sendToDatabase([$doctorUser]);
    }

    public function waitlistOffered(WaitlistSlotOffered $event): void
    {
        $entry = $event->entry;
        $siteId = $entry->tenantId();
        if (! $this->isDatabaseActive() || $siteId === null) {
            return;
        }

        $recipients = array_filter($this->receptionUsersForSite($siteId), ListaDeEspera::autorizado(...));
        if ($recipients === []) {
            return;
        }

        $this->message(
            title: __('espera.title'),
            body: __('espera.body', [
                'time' => $this->formatMoment($entry->slot_starts_at, $siteId),
                'site' => Site::query()->whereKey($siteId)->value('name'),
                'until' => $entry->offer_expires_at?->setTimezone($this->timezones->forSite($siteId))->format('H:i'),
            ]),
            icon: 'heroicon-o-queue-list',
            iconColor: 'success',
            url: WaitlistEntryResource::getUrl('index', panel: 'admin'),
        )->sendToDatabase(array_values($recipients));
    }

    public function appointmentExpired(Appointment $appointment): void
    {
        if (! $this->isDatabaseActive() || ! $this->settings->notifyAppointmentExpired()) {
            return;
        }

        $siteId = $this->siteIdOf($appointment);
        $recipients = [];

        $doctorUser = $this->activeDoctorUserForAppointment($appointment);
        if ($doctorUser instanceof User) {
            $recipients[(int) $doctorUser->getKey()] = $doctorUser;
        }

        foreach ($this->receptionUsersForSite($siteId) as $receptionUser) {
            $recipients[(int) $receptionUser->getKey()] = $receptionUser;
        }

        if ($recipients === []) {
            return;
        }

        $this->message(
            title: (string) __('sigcm.notifications.appointment_expired.title'),
            body: (string) __('sigcm.notifications.appointment_expired.body', [
                'id' => $appointment->getKey(),
                'time' => $this->formatMoment($appointment->starts_at, $siteId),
            ]),
            icon: 'heroicon-o-clock',
            iconColor: 'warning',
            url: AppointmentResource::getUrl('view', ['record' => $appointment->getKey()], panel: 'admin'),
        )->sendToDatabase(array_values($recipients));
    }

    public function unsignedDraftOverdue(MedicalConsultation $consultation, int $hours = 24): void
    {
        if (! $this->isDatabaseActive() || ! $this->settings->notifyUnsignedDraft24h()) {
            return;
        }

        $consultation->loadMissing(['doctor.user', 'appointment']);
        $doctorUser = $this->activeDoctorUser($consultation->doctor);

        if (! $doctorUser instanceof User) {
            return;
        }

        $title = (string) __('sigcm.notifications.unsigned_draft_24h.title');
        $siteId = $consultation->appointment instanceof Appointment ? $this->siteIdOf($consultation->appointment) : null;
        $url = MedicalConsultationResource::getUrl('edit', ['record' => $consultation->getKey()], panel: 'admin');

        if (UnsignedDraftReminder::recentlySent($doctorUser, $consultation->id, $title)) {
            return;
        }

        $message = $this->message(
            title: $title,
            body: (string) __('sigcm.notifications.unsigned_draft_24h.body', [
                'id' => $consultation->getKey(),
                'time' => $this->formatMoment($consultation->occurred_at, $siteId),
                'hours' => $hours,
            ]),
            icon: 'heroicon-o-document-text',
            iconColor: 'warning',
            url: $url,
        );

        $doctorUser->notify(new UnsignedDraftReminder($message->getDatabaseMessage(), $consultation->id));
    }

    public function diagnosticReportRegistered(DiagnosticReport $report): void
    {
        if (! $this->isDatabaseActive() || ! $this->settings->notifyDiagnosticReportRegistered()) {
            return;
        }

        $report->loadMissing(['clinicalOrder.consultation.doctor.user']);
        $order = $report->clinicalOrder;
        $consultation = $order instanceof ClinicalOrder ? $order->consultation : null;

        if (! $order instanceof ClinicalOrder || ! $consultation instanceof MedicalConsultation) {
            return;
        }

        $doctorUser = $this->activeDoctorUser($consultation->doctor);

        if (! $doctorUser instanceof User) {
            return;
        }

        $this->message(
            title: (string) __('sigcm.notifications.diagnostic_report_registered.title'),
            body: (string) __('sigcm.notifications.diagnostic_report_registered.body', [
                'order_id' => $order->getKey(),
                'consultation_id' => $consultation->getKey(),
            ]),
            icon: 'heroicon-o-beaker',
            iconColor: 'success',
            url: MedicalConsultationResource::getUrl('view', ['record' => $consultation->getKey()], panel: 'admin'),
        )->sendToDatabase([$doctorUser]);
    }

    private function isDatabaseActive(): bool
    {
        return $this->settings->databaseNotificationsEnabled();
    }

    private function siteIdOf(Appointment $appointment): ?int
    {
        $raw = $appointment->getAttribute('site_id');

        return is_numeric($raw) ? (int) $raw : null;
    }

    private function activeDoctorUserForAppointment(Appointment $appointment, ?int $excludeUserId = null): ?User
    {
        $appointment->loadMissing('doctor.user');

        return $this->activeDoctorUser($appointment->doctor, $excludeUserId);
    }

    private function activeDoctorUser(?Doctor $doctor, ?int $excludeUserId = null): ?User
    {
        $user = $doctor?->user;

        if (! $user instanceof User || ! (bool) $user->getAttribute('is_active')) {
            return null;
        }

        if ($excludeUserId !== null && (int) $user->getKey() === $excludeUserId) {
            return null;
        }

        return $user;
    }

    /**
     * Recepcionistas activos asignados a la sede de la cita (por permiso Shield).
     *
     * @return list<User>
     */
    private function receptionUsersForSite(?int $siteId): array
    {
        if ($siteId === null) {
            return [];
        }

        /** @var list<User> $users */
        $users = User::query()
            ->where('is_active', true)
            ->whereHas('sites', fn (Builder $sites): Builder => $sites->whereKey($siteId))
            ->get()
            ->filter(static fn (User $user): bool => $user->can('View:RecepcionHoy'))
            ->values()
            ->all();

        return $users;
    }

    private function isTodayOrTomorrow(CarbonInterface $moment, ?int $siteId): bool
    {
        $tz = $this->timezones->forSite($siteId);
        $localNow = now()->setTimezone($tz);
        $windowStart = $localNow->copy()->startOfDay();
        $windowEnd = $localNow->copy()->addDay()->endOfDay();
        $localMoment = $moment->copy()->setTimezone($tz);

        return $localMoment->betweenIncluded($windowStart, $windowEnd);
    }

    private function formatMoment(CarbonInterface $moment, ?int $siteId): string
    {
        return $moment->copy()->setTimezone($this->timezones->forSite($siteId))->format('d/m/Y H:i');
    }

    private function message(
        string $title,
        string $body,
        string $icon,
        string $iconColor,
        string $url,
    ): Notification {
        return Notification::make()
            ->title($title)
            ->body($body)
            ->icon($icon)
            ->iconColor($iconColor)
            ->actions([
                Action::make('ver')
                    ->label(__('sigcm.notifications.view_action'))
                    ->url($url)
                    ->button()
                    ->markAsRead(),
            ]);
    }
}
