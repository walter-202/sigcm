<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;

enum EpisodeStatus: string implements HasColor, HasDescription, HasIcon, HasLabel
{
    case Active = 'active';
    case Resolved = 'resolved';
    case Suspended = 'suspended';

    public function getLabel(): string
    {
        return __("enums.episode_status.{$this->value}");
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Active => 'info',
            self::Resolved => 'success',
            self::Suspended => 'warning',
        };
    }

    public function getIcon(): Heroicon
    {
        return match ($this) {
            self::Active => Heroicon::OutlinedPlayCircle,
            self::Resolved => Heroicon::OutlinedCheckCircle,
            self::Suspended => Heroicon::OutlinedPauseCircle,
        };
    }

    public function getDescription(): string
    {
        return __("enums.episode_status_description.{$this->value}");
    }
}
