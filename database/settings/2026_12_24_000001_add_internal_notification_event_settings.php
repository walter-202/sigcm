<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Exceptions\SettingAlreadyExists;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    /**
     * @var list<string>
     */
    private const array PROPERTIES = [
        'notifications.notify_patient_checked_in',
        'notifications.notify_appointment_today_tomorrow_changed',
        'notifications.notify_appointment_expired',
        'notifications.notify_unsigned_draft_24h',
        'notifications.notify_diagnostic_report_registered',
    ];

    public function up(): void
    {
        foreach (self::PROPERTIES as $property) {
            try {
                $this->migrator->add($property, true);
            } catch (SettingAlreadyExists) {
                // Ya existe: conservar el valor configurado.
            }
        }
    }

    public function down(): void
    {
        foreach (self::PROPERTIES as $property) {
            if ($this->migrator->exists($property)) {
                $this->migrator->delete($property);
            }
        }
    }
};
