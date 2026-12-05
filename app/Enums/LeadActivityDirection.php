<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;
use Illuminate\Contracts\Support\Htmlable;

enum LeadActivityDirection: string implements HasLabel
{
    case Out = 'out';
    case In = 'in';

    public function getLabel(): string|Htmlable|null
    {
        return match ($this) {
            self::Out => 'Out',
            self::In => 'In',
        };
    }
}
