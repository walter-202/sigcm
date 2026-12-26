<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    private const KEYS = ['agenda.doctor_windows', 'agenda.closures'];

    public function up(): void
    {
        foreach (self::KEYS as $key) {
            if (! $this->migrator->exists($key)) {
                $this->migrator->add($key, []);
            }
        }
    }

    public function down(): void
    {
        foreach (self::KEYS as $key) {
            if ($this->migrator->exists($key)) {
                $this->migrator->delete($key);
            }
        }
    }
};
