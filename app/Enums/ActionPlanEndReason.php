<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;
use Illuminate\Contracts\Support\Htmlable;

enum ActionPlanEndReason: string implements HasLabel
{
    case Lost = 'lost';
    case Sale = 'sale';
    case Manual = 'manual';
    case Deactivated = 'deactivated';

    public function getLabel(): string|Htmlable|null
    {
        return match ($this) {
            self::Lost => 'Lead lost',
            self::Sale => 'Sale created',
            self::Manual => 'Removed from plan',
            self::Deactivated => 'Plan deactivated',
        };
    }
}
