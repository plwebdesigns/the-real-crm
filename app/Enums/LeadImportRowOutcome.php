<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;
use Illuminate\Contracts\Support\Htmlable;

enum LeadImportRowOutcome: string implements HasLabel
{
    case Created = 'created';
    case Updated = 'updated';
    case Skipped = 'skipped';
    case Failed = 'failed';

    public function getLabel(): string|Htmlable|null
    {
        return match ($this) {
            self::Created => 'Created',
            self::Updated => 'Updated',
            self::Skipped => 'Skipped',
            self::Failed => 'Failed',
        };
    }
}
