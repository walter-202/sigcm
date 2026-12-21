<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;

enum AppointmentStatus: string implements HasColor, HasDescription, HasIcon, HasLabel
{
    case Pending = 'pending';
    case Confirmed = 'confirmed';
    case CheckedIn = 'checked_in';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case NoShow = 'no_show';
    case Expired = 'expired';

    public function getLabel(): string
    {
        return __("enums.appointment_status.{$this->value}");
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::Confirmed => 'info',
            self::CheckedIn => 'primary',
            self::Completed => 'success',
            self::Cancelled => 'danger',
            self::NoShow, self::Expired => 'gray',
        };
    }

    public function getIcon(): Heroicon
    {
        return match ($this) {
            self::Pending => Heroicon::OutlinedClock,
            self::Confirmed => Heroicon::OutlinedCheckCircle,
            self::CheckedIn => Heroicon::OutlinedCheckBadge,
            self::Completed => Heroicon::OutlinedCheck,
            self::Cancelled => Heroicon::OutlinedXCircle,
            self::NoShow => Heroicon::OutlinedUserMinus,
            self::Expired => Heroicon::OutlinedExclamationTriangle,
        };
    }

    public function getDescription(): string
    {
        return __("enums.appointment_status_description.{$this->value}");
    }

    /**
     * Colores `[fondo, texto]` para eventos del calendario.
     *
     * @return array{0: string, 1: string}
     */
    public function calendarColors(): array
    {
        return match ($this) {
            self::Pending => ['#FEF3C7', '#92400E'],
            self::Confirmed => ['#DBEAFE', '#1E40AF'],
            self::CheckedIn => ['#CCFBF1', '#115E59'],
            self::Completed => ['#DCFCE7', '#166534'],
            self::Cancelled => ['#FEE2E2', '#991B1B'],
            self::NoShow => ['#E2E8F0', '#334155'],
            self::Expired => ['#EDE9FE', '#5B21B6'],
        };
    }

    /**
     * Estados que ocupan la agenda y cuentan para el control de solapamiento.
     */
    public function isActive(): bool
    {
        return in_array($this, self::activeCases(), true);
    }

    /**
     * Estados que ya no admiten cambios de flujo: solo corrección auditada.
     */
    public function isTerminal(): bool
    {
        return in_array($this, [self::Completed, self::Cancelled, self::NoShow, self::Expired], true);
    }

    /**
     * Estados válidos al crear una cita: una cita no nace atendida ni cerrada.
     *
     * @return array<int, self>
     */
    public static function schedulableCases(): array
    {
        return [self::Pending, self::Confirmed];
    }

    /**
     * @return array<int, self>
     */
    public static function activeCases(): array
    {
        return [self::Pending, self::Confirmed, self::CheckedIn];
    }

    /**
     * @return array<int, string>
     */
    public static function activeValues(): array
    {
        return array_map(static fn (self $status): string => $status->value, self::activeCases());
    }
}
