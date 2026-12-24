<?php

declare(strict_types=1);

namespace Walter\Waitlist\Enums;

enum WaitlistStatus: string
{
    case Waiting = 'waiting';
    case Offered = 'offered';
    case Booked = 'booked';
    case Expired = 'expired';
    case Cancelled = 'cancelled';

    /**
     * @return list<string>
     */
    public static function activeValues(): array
    {
        return [self::Waiting->value, self::Offered->value];
    }

    public function isActive(): bool
    {
        return in_array($this, [self::Waiting, self::Offered], true);
    }

    public function canLeave(): bool
    {
        return $this->isActive();
    }

    public function label(): string
    {
        return (string) __("waitlist::messages.status.{$this->value}");
    }
}
