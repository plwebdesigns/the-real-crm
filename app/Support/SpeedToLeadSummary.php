<?php

namespace App\Support;

/**
 * Average and median minutes from assignment to first touch.
 *
 * `waitingCount` is filled for the office summary. Per-agent and per-source
 * summaries leave it at zero.
 */
readonly class SpeedToLeadSummary
{
    public function __construct(
        public ?float $averageMinutes,
        public ?float $medianMinutes,
        public int $touchedCount,
        public int $waitingCount,
    ) {}

    public static function empty(): self
    {
        return new self(
            averageMinutes: null,
            medianMinutes: null,
            touchedCount: 0,
            waitingCount: 0,
        );
    }

    public function formattedAverage(): string
    {
        return SpeedToLead::formatMinutes($this->averageMinutes);
    }

    public function formattedMedian(): string
    {
        return SpeedToLead::formatMinutes($this->medianMinutes);
    }
}
