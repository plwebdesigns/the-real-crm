<?php

namespace App\Support\Ops;

use App\Enums\UserRole;
use App\Filament\Pages\SystemStatus;
use App\Mail\OpsAlertMail;
use App\Models\User;
use App\Notifications\BackgroundJobFailed;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Throwable;

final class FailedJobAlerter
{
    public function alert(JobFailed $event): void
    {
        $class = $this->jobClass($event->job);
        $queue = $event->job->getQueue() ?: 'default';
        $windowKey = 'ops-alert:'.$class;
        $skippedKey = 'ops-alert-skipped:'.$class;

        if (! Cache::add($windowKey, true, now()->addMinutes(30))) {
            Cache::put($skippedKey, ((int) Cache::get($skippedKey, 0)) + 1, now()->addDay());

            return;
        }

        $skipped = (int) Cache::pull($skippedKey, 0);
        $failedAt = now();

        User::query()
            ->whereIn('role', [UserRole::Broker, UserRole::SuperAdmin])
            ->whereNull('deactivated_at')
            ->orderBy('id')
            ->get()
            ->each(function (User $user) use ($class, $queue, $skipped, $failedAt): void {
                $user->notify(new BackgroundJobFailed($class, $queue, $skipped, $failedAt));
            });

        $this->sendDirectEmail($class, $queue, $skipped, $failedAt);
    }

    private function jobClass(Job $job): string
    {
        $name = $job->resolveName();

        return is_string($name) && $name !== '' ? $name : 'Unknown job';
    }

    private function sendDirectEmail(string $class, string $queue, int $skipped, CarbonInterface $failedAt): void
    {
        $email = config('ops.alert_email');

        if (! is_string($email) || ! filled(trim($email))) {
            return;
        }

        try {
            Mail::to(trim($email))->send(new OpsAlertMail(
                jobName: class_basename($class),
                queue: $queue,
                failedAt: $failedAt->copy()->timezone(HealthReport::DisplayTimezone)->format('M j, Y g:i A T'),
                skipped: $skipped,
                statusUrl: SystemStatus::getUrl(panel: 'app'),
            ));
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
