<?php

declare(strict_types=1);

namespace App\Support\Settings;

use App\Settings\AgendaSettings;
use App\Settings\BrandSettings;
use App\Settings\NotificationSettings;
use App\Settings\PatientSettings;
use App\Settings\SecuritySettings;
use Filament\Support\Colors\Color;
use Throwable;

/**
 * Punto único de lectura de los ajustes del sistema (#35).
 *
 * `spatie/laravel-settings` ya sirve los valores desde la caché configurada en
 * `config/settings.php`; esta clase solo evita que un despliegue a medio migrar
 * (tabla `settings` ausente) rompa la agenda o el panel, y concentra las
 * conversiones y los respaldos a `config/sigcm.php`.
 */
final class SettingsReader
{
    public function agenda(): AgendaSettings
    {
        return $this->resolve(AgendaSettings::class);
    }

    /** @return array{doctor_windows: list<array<string, mixed>>, closures: list<array<string, mixed>>} */
    public function availabilityRules(): array
    {
        return $this->guard(fn (): array => [
            'doctor_windows' => $this->agenda()->doctor_windows,
            'closures' => $this->agenda()->closures,
        ], ['doctor_windows' => [], 'closures' => []]);
    }

    public function security(): SecuritySettings
    {
        return $this->resolve(SecuritySettings::class);
    }

    public function notifications(): NotificationSettings
    {
        return $this->resolve(NotificationSettings::class);
    }

    public function brand(): BrandSettings
    {
        return $this->resolve(BrandSettings::class);
    }

    public function patients(): PatientSettings
    {
        return $this->resolve(PatientSettings::class);
    }

    /**
     * Duración estándar del bloque de atención, en minutos.
     */
    public function slotMinutes(): int
    {
        $fallback = max(5, (int) config('sigcm.appointments.slot_minutes', 30));

        return $this->guard(fn (): int => max(5, $this->agenda()->slot_minutes), $fallback);
    }

    /**
     * Minutos de tolerancia tras el fin de una cita antes de vencerla.
     */
    public function expiryGraceMinutes(): int
    {
        $fallback = max(0, (int) config('sigcm.appointments.expiry_grace_minutes', 60));

        return $this->guard(fn (): int => max(0, $this->agenda()->expiry_grace_minutes), $fallback);
    }

    /**
     * Anticipación mínima para reservar, en minutos.
     */
    public function minBookingLeadMinutes(): int
    {
        return $this->guard(fn (): int => max(0, $this->agenda()->min_booking_lead_minutes), 0);
    }

    /**
     * Anticipación máxima para reservar, en días.
     */
    public function maxBookingLeadDays(): int
    {
        return $this->guard(fn (): int => max(1, $this->agenda()->max_booking_lead_days), 90);
    }

    /**
     * Nombre de marca configurado, con el texto traducido como respaldo.
     */
    public function brandName(): string
    {
        return $this->guard(
            fn (): string => filled($this->brand()->name) ? (string) $this->brand()->name : (string) __('sigcm.brand_name'),
            (string) __('sigcm.brand_name'),
        );
    }

    /**
     * Paleta del color primario configurado; si el valor no es un hex válido se
     * conserva el teal actual del panel.
     *
     * @return array<int, string>
     */
    public function primaryColorPalette(): array
    {
        return $this->guard(function (): array {
            $hex = (string) $this->brand()->primary_color;

            if (preg_match('/^#[0-9a-fA-F]{6}$/', $hex) !== 1) {
                return Color::Teal;
            }

            return Color::hex($hex);
        }, Color::Teal);
    }

    /**
     * Roles para los cuales el doble factor (MFA) es obligatorio al entrar al panel.
     *
     * @return list<string>
     */
    public function mfaRequiredRoles(): array
    {
        return $this->guard(
            fn (): array => array_values(array_filter(
                array_map(strval(...), $this->security()->mfa_required_roles),
                fn (string $role): bool => $role !== '',
            )),
            SecuritySettings::defaultMfaRoles(),
        );
    }

    /**
     * Indica si los usuarios pueden posponer temporalmente la configuración de MFA.
     */
    public function allowMfaDeferral(): bool
    {
        return $this->guard(
            fn (): bool => (bool) $this->security()->allow_mfa_deferral,
            true,
        );
    }

    /**
     * Indica si se solicita contraseña al firmar una consulta (#25).
     */
    public function requirePasswordOnSign(): bool
    {
        return $this->guard(
            fn (): bool => (bool) $this->security()->require_password_on_sign,
            true,
        );
    }

    /**
     * Ventana de gracia (en minutos) tras autenticarse antes de volver a exigir contraseña al firmar.
     */
    public function signaturePasswordGraceMinutes(): int
    {
        return $this->guard(
            fn (): int => max(0, (int) $this->security()->signature_password_grace_minutes),
            15,
        );
    }

    /**
     * Tipos de documento aceptados en el alta de pacientes.
     *
     * @return list<string>
     */
    public function documentTypes(): array
    {
        return $this->guard(
            fn (): array => array_map(strval(...), $this->patients()->document_types),
            ['CI', 'PASAPORTE'],
        );
    }

    /**
     * Indica si el canal interno de notificaciones en base de datos está activo (#29).
     */
    public function databaseNotificationsEnabled(): bool
    {
        return $this->guard(fn (): bool => (bool) $this->notifications()->database_channel_enabled, true);
    }

    public function notifyPatientCheckedIn(): bool
    {
        return $this->guard(fn (): bool => (bool) $this->notifications()->notify_patient_checked_in, true);
    }

    public function notifyAppointmentTodayTomorrowChanged(): bool
    {
        return $this->guard(fn (): bool => (bool) $this->notifications()->notify_appointment_today_tomorrow_changed, true);
    }

    public function notifyAppointmentCancelled(): bool
    {
        return $this->guard(fn (): bool => (bool) $this->notifications()->notify_appointment_cancelled, true);
    }

    public function notifyAppointmentExpired(): bool
    {
        return $this->guard(fn (): bool => (bool) $this->notifications()->notify_appointment_expired, true);
    }

    public function notifyUnsignedDraft24h(): bool
    {
        return $this->guard(fn (): bool => (bool) $this->notifications()->notify_unsigned_draft_24h, true);
    }

    public function notifyPaymentReported(): bool
    {
        return $this->guard(fn (): bool => (bool) $this->notifications()->notify_payment_reported, true);
    }

    public function notifyDiagnosticReportRegistered(): bool
    {
        return $this->guard(fn (): bool => (bool) $this->notifications()->notify_diagnostic_report_registered, true);
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $settingsClass
     * @return T
     */
    private function resolve(string $settingsClass): object
    {
        return app($settingsClass);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @param  T  $fallback
     * @return T
     */
    private function guard(callable $callback, mixed $fallback): mixed
    {
        try {
            return $callback();
        } catch (Throwable) {
            // Base sin la tabla de ajustes (despliegue parcial): no romper agenda.
            return $fallback;
        }
    }
}
