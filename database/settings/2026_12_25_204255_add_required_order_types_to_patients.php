<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    private const KEY = 'patients.consent_required_order_types';

    public function up(): void
    {
        if (! $this->migrator->exists(self::KEY)) {
            $this->migrator->add(self::KEY, []);
        }
    }

    public function down(): void
    {
        if ($this->migrator->exists(self::KEY)) {
            $this->migrator->delete(self::KEY);
        }
    }
};
