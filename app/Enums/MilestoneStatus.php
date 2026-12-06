<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;
use Illuminate\Contracts\Support\Htmlable;

enum MilestoneStatus: string implements HasColor, HasLabel
{
    case Open = 'open';
    case Completed = 'completed';
    case Skipped = 'skipped';

    public function getLabel(): string|Htmlable|null
    {
        return match ($this) {
            self::Open => 'Open',
            self::Completed => 'Completed',
            self::Skipped => 'Skipped',
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::Open => 'info',
            self::Completed => 'success',
            self::Skipped => 'gray',
        };
    }
}
