<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;
use Illuminate\Contracts\Support\Htmlable;

enum AuditChannel: string implements HasLabel
{
    case Web = 'web';
    case Api = 'api';
    case Intake = 'intake';
    case System = 'system';

    public function getLabel(): string|Htmlable|null
    {
        return match ($this) {
            self::Web => 'Web',
            self::Api => 'API',
            self::Intake => 'Intake',
            self::System => 'System',
        };
    }
}
