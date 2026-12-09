<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;

enum FollowUpStatus: string implements HasColor, HasIcon, HasLabel
{
    case Pending = 'pending';
    case Scheduled = 'scheduled';
    case Completed = 'completed';
    case Missed = 'missed';
    case Cancelled = 'cancelled';

    public function getLabel(): string
    {
        return __("enums.follow_up_status.{$this->value}");
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Completed => 'success',
            self::Scheduled => 'info',
            self::Missed, self::Cancelled => 'danger',
            self::Pending => 'warning',
        };
    }

    public function getIcon(): Heroicon
    {
        return match ($this) {
            self::Pending => Heroicon::OutlinedClock,
            self::Scheduled => Heroicon::OutlinedCalendarDays,
            self::Completed => Heroicon::OutlinedCheckBadge,
            self::Missed => Heroicon::OutlinedExclamationTriangle,
            self::Cancelled => Heroicon::OutlinedXCircle,
        };
    }
}
