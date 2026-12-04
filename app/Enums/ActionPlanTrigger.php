<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;
use Illuminate\Contracts\Support\Htmlable;

enum ActionPlanTrigger: string implements HasLabel
{
    case NewLead = 'new_lead';
    case StatusChange = 'status_change';

    public function getLabel(): string|Htmlable|null
    {
        return match ($this) {
            self::NewLead => 'New lead',
            self::StatusChange => 'Lead status changes',
        };
    }
}
