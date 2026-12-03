<?php

declare(strict_types=1);

use App\Settings\BrandSettings;
use App\Settings\ClinicScheduleSettings;
use App\Settings\SecuritySettings;
use Illuminate\Support\Facades\DB;
use Spatie\LaravelSettings\Exceptions\SettingAlreadyExists;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * Valores iniciales de los cinco grupos de ajustes.
 *
 * El horario de atención que ya estaba guardado en `clinic_settings` se traslada
 * a `agenda.openings` para no perder configuración existente. Si no hay horario
 * guardado, se siembra el de `config/sigcm.php`.
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->addIfMissing('agenda.slot_minutes', (int) config('sigcm.appointments.slot_minutes', 30));
        $this->addIfMissing('agenda.allowed_slot_minutes', [30, 45]);
        $this->addIfMissing('agenda.expiry_grace_minutes', (int) config('sigcm.appointments.expiry_grace_minutes', 60));
        $this->addIfMissing('agenda.min_booking_lead_minutes', 0);
        $this->addIfMissing('agenda.max_booking_lead_days', 90);
        $this->addIfMissing('agenda.openings', $this->legacyOpenings());

        $this->addIfMissing('security.mfa_required_roles', SecuritySettings::defaultMfaRoles());
        $this->addIfMissing('security.require_password_on_sign', true);
        $this->addIfMissing('security.signature_password_grace_minutes', 15);

        $this->addIfMissing('notifications.database_channel_enabled', true);
        $this->addIfMissing('notifications.mail_channel_enabled', false);
        $this->addIfMissing('notifications.whatsapp_channel_enabled', false);
        $this->addIfMissing('notifications.notify_appointment_confirmed', true);
        $this->addIfMissing('notifications.notify_appointment_cancelled', true);
        $this->addIfMissing('notifications.notify_consultation_signed', false);

        $this->addIfMissing('brand.name', BrandSettings::defaultName());
        $this->addIfMissing('brand.logo_path', null);
        $this->addIfMissing('brand.favicon_path', null);
        $this->addIfMissing('brand.primary_color', '#0d9488');

        $this->addIfMissing('patients.document_types', ['CI', 'PASAPORTE']);
        $this->addIfMissing('patients.require_document', false);
    }

    /**
     * Siembra un valor sin pisar uno ya guardado (la migración es idempotente
     * sobre bases que ya tenían ajustes de una corrida anterior).
     */
    private function addIfMissing(string $property, mixed $value): void
    {
        try {
            $this->migrator->add($property, $value);
        } catch (SettingAlreadyExists) {
            // Ya existe: se respeta el valor guardado.
        }
    }

    /**
     * Horario guardado en la pantalla anterior, o el de `config/sigcm.php`.
     *
     * @return array<int, list<array{opens_at: string, closes_at: string}>>
     */
    private function legacyOpenings(): array
    {
        $stored = null;

        try {
            $stored = DB::table('clinic_settings')->where('key', 'clinic.schedule')->value('value');
        } catch (Throwable) {
            // Instalación parcial: se usa el horario por defecto.
        }

        if (filled($stored)) {
            $decoded = json_decode((string) $stored, true);
            $openings = is_array($decoded) && is_array($decoded['openings'] ?? null)
                ? $decoded['openings']
                : (is_array($decoded) ? $decoded : []);

            $normalized = ClinicScheduleSettings::fromArray($openings)->toArray();

            if (array_filter($normalized) !== []) {
                return $normalized;
            }
        }

        return ClinicScheduleSettings::defaults()->toArray();
    }
};
