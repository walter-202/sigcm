<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('notifications.notify_payment_reported', true);
    }

    public function down(): void
    {
        $this->migrator->delete('notifications.notify_payment_reported');
    }
};
