<?php

namespace App\Jobs;

use App\Models\IntakeRequest;
use App\Support\IntakeProcessor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProcessIntakeLead implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [10, 60];

    public function __construct(public IntakeRequest $intakeRequest) {}

    public function handle(IntakeProcessor $processor): void
    {
        $processor->process($this->intakeRequest);
    }
}
