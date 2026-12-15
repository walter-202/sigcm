<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Exceptions\SettingAlreadyExists;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        try {
            $this->migrator->add('security.allow_mfa_deferral', true);
        } catch (SettingAlreadyExists) {
            // Ya existe: conservar valor configurado.
        }
    }

    public function down(): void
    {
        if ($this->migrator->exists('security.allow_mfa_deferral')) {
            $this->migrator->delete('security.allow_mfa_deferral');
        }
    }
};
