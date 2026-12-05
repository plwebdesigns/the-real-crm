<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;
use Illuminate\Contracts\Support\Htmlable;

enum LeadImportStatus: string implements HasLabel
{
    case Draft = 'draft';
    case Pending = 'pending';
    case Processing = 'processing';
    case Completed = 'completed';
    case Failed = 'failed';
    case Undone = 'undone';

    public function getLabel(): string|Htmlable|null
    {
        return match ($this) {
            self::Draft => 'Not started',
            self::Pending => 'Queued',
            self::Processing => 'Running',
            self::Completed => 'Completed',
            self::Failed => 'Failed',
            self::Undone => 'Undone',
        };
    }
}
