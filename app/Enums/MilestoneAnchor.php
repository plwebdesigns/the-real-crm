<?php

namespace App\Enums;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Filament\Support\Contracts\HasLabel;
use Illuminate\Contracts\Support\Htmlable;

enum MilestoneAnchor: string implements HasLabel
{
    case Contract = 'contract';
    case Close = 'close';

    public function getLabel(): string|Htmlable|null
    {
        return match ($this) {
            self::Contract => 'Contract date',
            self::Close => 'Expected close',
        };
    }

    /**
     * Calendar-day offset in the application timezone.
     *
     * The anchor is a date, not a timestamp. Reparsing the date string avoids
     * a daylight-saving shift moving the due day backward or forward.
     */
    public function dueOn(?CarbonInterface $anchorDate, int $offsetDays): ?string
    {
        if (! $anchorDate instanceof CarbonInterface) {
            return null;
        }

        $timezone = (string) config('app.timezone');

        return CarbonImmutable::parse($anchorDate->toDateString(), $timezone)
            ->startOfDay()
            ->addDays($offsetDays)
            ->toDateString();
    }
}
