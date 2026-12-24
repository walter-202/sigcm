<?php

declare(strict_types=1);

namespace Walter\Inventory\Enums;

enum ItemType: string
{
    case Medication = 'medication';
    case Material = 'material';
    case Consumable = 'consumable';

    public function label(): string
    {
        return (string) __("inventory::messages.item_type.{$this->value}");
    }
}
