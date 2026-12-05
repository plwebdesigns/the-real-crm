<?php

namespace App\Jobs;

use App\Enums\LeadImportStatus;
use App\Models\LeadImport;
use App\Models\User;
use App\Notifications\LeadImportFinished;
use App\Support\LeadImportProcessor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

class ProcessLeadImport implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [10, 30, 60];

    public function __construct(public int $leadImportId) {}

    public function handle(LeadImportProcessor $processor): void
    {
        $lock = Cache::lock('lead-import:'.$this->leadImportId, 120);

        if (! $lock->get()) {
            if (config('queue.default') !== 'sync') {
                $this->release(5);
            }

            return;
        }

        $continue = false;

        try {
            $import = LeadImport::query()->find($this->leadImportId);

            if (! $import instanceof LeadImport) {
                return;
            }

            if (! in_array($import->status, [LeadImportStatus::Pending, LeadImportStatus::Processing], true)) {
                return;
            }

            if ($import->status === LeadImportStatus::Pending) {
                $import->forceFill([
                    'status' => LeadImportStatus::Processing,
                    'started_at' => $import->started_at ?? now(),
                ])->save();
            }

            $processor->processChunk($import);
            $import->refresh();

            if ($import->hasMoreRows()) {
                $continue = true;
            } else {
                $processor->complete($import);
            }
        } finally {
            $lock->release();
        }

        if ($continue) {
            self::dispatch($this->leadImportId);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $import = LeadImport::query()->find($this->leadImportId);

        if (! $import instanceof LeadImport || in_array($import->status, [LeadImportStatus::Completed, LeadImportStatus::Undone], true)) {
            return;
        }

        $import->forceFill([
            'status' => LeadImportStatus::Failed,
            'error_message' => 'The import stopped before every row finished.',
            'completed_at' => now(),
        ])->save();

        if ($import->user instanceof User) {
            $import->user->notify(new LeadImportFinished($import));
        }

        report($exception);
    }
}
