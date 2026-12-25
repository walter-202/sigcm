<?php

declare(strict_types=1);

namespace App\Filament\Clusters\Configuracion\Pages;

use App\Filament\Clusters\Configuracion\ConfiguracionCluster;
use App\Settings\NotificationSettings;
use BackedEnum;
use Filament\Forms\Components\Toggle;
use Filament\Pages\SettingsPage;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

/**
 * Canales y eventos de aviso (#35, decisión D9).
 */
class NotificationSettingsPage extends SettingsPage
{
    protected static string $settings = NotificationSettings::class;

    protected static ?string $cluster = ConfiguracionCluster::class;

    protected static ?int $navigationSort = 3;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBell;

    public function getTitle(): string
    {
        return __('ajustes.notifications.title');
    }

    public function getSubheading(): ?string
    {
        return __('ajustes.notifications.subtitle');
    }

    public static function getNavigationLabel(): string
    {
        return __('ajustes.notifications.nav');
    }

    public static function canAccess(): bool
    {
        return Auth::user()?->can(ConfiguracionCluster::PERMISSION) ?? false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('ajustes.notifications.section_channels'))
                    ->description(__('ajustes.notifications.section_channels_desc'))
                    ->columnSpanFull()
                    ->schema([
                        Toggle::make('database_channel_enabled')
                            ->label(__('ajustes.notifications.database_channel_enabled')),
                        Toggle::make('mail_channel_enabled')
                            ->label(__('ajustes.notifications.mail_channel_enabled'))
                            ->disabled(),
                        Toggle::make('whatsapp_channel_enabled')
                            ->label(__('ajustes.notifications.whatsapp_channel_enabled'))
                            ->disabled(),
                    ])
                    ->columns(1),
                Section::make(__('ajustes.notifications.section_events'))
                    ->columnSpanFull()
                    ->schema([
                        Toggle::make('notify_patient_checked_in')
                            ->label(__('ajustes.notifications.notify_patient_checked_in')),
                        Toggle::make('notify_appointment_today_tomorrow_changed')
                            ->label(__('ajustes.notifications.notify_appointment_today_tomorrow_changed')),
                        Toggle::make('notify_appointment_expired')
                            ->label(__('ajustes.notifications.notify_appointment_expired')),
                        Toggle::make('notify_unsigned_draft_24h')
                            ->label(__('ajustes.notifications.notify_unsigned_draft_24h')),
                        Toggle::make('notify_diagnostic_report_registered')
                            ->label(__('ajustes.notifications.notify_diagnostic_report_registered')),
                        Toggle::make('notify_payment_reported')
                            ->label(__('ajustes.notifications.notify_payment_reported')),
                        Toggle::make('notify_appointment_confirmed')
                            ->label(__('ajustes.notifications.notify_appointment_confirmed')),
                        Toggle::make('notify_appointment_cancelled')
                            ->label(__('ajustes.notifications.notify_appointment_cancelled')),
                        Toggle::make('notify_consultation_signed')
                            ->label(__('ajustes.notifications.notify_consultation_signed')),
                    ])
                    ->columns(['default' => 1, 'md' => 2]),
            ]);
    }
}
