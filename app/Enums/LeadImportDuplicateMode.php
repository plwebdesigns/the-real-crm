<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;
use Illuminate\Contracts\Support\Htmlable;

enum LeadImportDuplicateMode: string implements HasLabel
{
    case Skip = 'skip';
    case Update = 'update';

    public function getLabel(): string|Htmlable|null
    {
        return match ($this) {
            self::Skip => 'Skip duplicates',
            self::Update => 'Update duplicates',
        };
    }
}
