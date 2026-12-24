<?php

declare(strict_types=1);

namespace Walter\Inventory\Enums;

enum MovementType: string
{
    case StockIn = 'stock_in';
    case DispenseOut = 'dispense_out';
    case Adjustment = 'adjustment';
    case ReturnIn = 'return_in';
    case WasteOut = 'waste_out';

    public function label(): string
    {
        return (string) __("inventory::messages.movement_type.{$this->value}");
    }
}
