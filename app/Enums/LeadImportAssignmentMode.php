<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;
use Illuminate\Contracts\Support\Htmlable;

enum LeadImportAssignmentMode: string implements HasLabel
{
    case Column = 'column';
    case RoundRobin = 'round_robin';

    public function getLabel(): string|Htmlable|null
    {
        return match ($this) {
            self::Column => 'By column',
            self::RoundRobin => 'Round-robin',
        };
    }
}
