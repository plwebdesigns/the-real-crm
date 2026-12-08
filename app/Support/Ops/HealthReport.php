<?php

namespace App\Support\Ops;

use App\Models\SystemHeartbeat;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Throwable;

final class HealthReport
{
    public const DisplayTimezone = 'America/New_York';

    private const WarnAfterSeconds = 180;

    private const FailAfterSeconds = 600;

    private const BacklogWarnCount = 100;

    private const DefaultFromAddress = 'hello@example.com';

    /**
     * @return list<HealthStatus>
     */
    public function checks(): array
    {
        return [
            $this->environment(),
            $this->configCached(),
            $this->mailer(),
            $this->fromAddress(),
            $this->inbound(),
            $this->scheduler(),
            $this->queueWorker(),
            $this->queueBacklog(),
            $this->failedJobs(),
            $this->nightlyReset(),
            $this->database(),
        ];
    }

    /**
     * Reminders and mail are recorded, but a missing row is not a health failure.
     *
     * @return list<array{label: string, summary: string}>
     */
    public function recordedSignals(): array
    {
        return [
            $this->recordedSignal('Reminders', SystemHeartbeat::Reminders),
            $this->recordedSignal('Mail', SystemHeartbeat::MailSent),
        ];
    }

    /**
     * @param  list<HealthStatus>  $checks
     */
    public function failed(array $checks): bool
    {
        return array_any($checks, fn (HealthStatus $check): bool => $check->failed());
    }

    private function environment(): HealthStatus
    {
        $environment = app()->environment();
        $debug = (bool) config('app.debug');
        $summary = $environment.', debug '.($debug ? 'on' : 'off');

        if ($environment === 'production' && $debug) {
            return $this->status('environment', 'Environment', HealthStatus::Fail, 'APP_DEBUG is true in production');
        }

        return $this->status('environment', 'Environment', HealthStatus::Ok, $summary);
    }

    private function configCached(): HealthStatus
    {
        if (app()->configurationIsCached()) {
            return $this->status('config_cached', 'Config cached', HealthStatus::Ok, 'cached');
        }

        return $this->status('config_cached', 'Config cached', HealthStatus::Warn, 'not cached');
    }

    private function mailer(): HealthStatus
    {
        $mailer = (string) config('mail.default');
        $domainSet = filled(config('services.mailgun.domain'));
        $secretSet = filled(config('services.mailgun.secret'));
        $fromSet = filled(config('mail.from.address'));

        if (app()->isProduction() && in_array($mailer, ['log', 'array'], true)) {
            return $this->status('mailer', 'Mailer', HealthStatus::Fail, $mailer.' mailer in production');
        }

        if ($mailer === 'mailgun' && (! $domainSet || ! $secretSet)) {
            $missing = array_values(array_filter([
                $domainSet ? null : 'domain missing',
                $secretSet ? null : 'secret missing',
            ]));

            return $this->status('mailer', 'Mailer', HealthStatus::Fail, 'Mailgun '.implode(', ', $missing));
        }

        if ($mailer === 'mailgun' && $domainSet && $secretSet && $fromSet) {
            return $this->status('mailer', 'Mailer', HealthStatus::Ok, 'mailgun, domain set, secret set, from address set');
        }

        if ($mailer === 'mailgun') {
            return $this->status('mailer', 'Mailer', HealthStatus::Warn, 'mailgun, from address missing');
        }

        return $this->status('mailer', 'Mailer', HealthStatus::Warn, $mailer.' mailer');
    }

    private function fromAddress(): HealthStatus
    {
        $address = config('mail.from.address');

        if (! is_string($address) || $address === '') {
            return $this->status('from_address', 'From address', HealthStatus::Warn, 'missing');
        }

        if ($address === self::DefaultFromAddress) {
            return $this->status('from_address', 'From address', HealthStatus::Warn, 'default placeholder');
        }

        return $this->status('from_address', 'From address', HealthStatus::Ok, 'set');
    }

    private function inbound(): HealthStatus
    {
        $keySet = filled(config('services.mailgun.webhook_signing_key'));
        $domainSet = filled(config('services.mailgun.inbound_domain'));

        if ($keySet && $domainSet) {
            return $this->status('inbound', 'Inbound', HealthStatus::Ok, 'signing key set, inbound domain set');
        }

        $missing = array_values(array_filter([
            $keySet ? null : 'signing key missing',
            $domainSet ? null : 'inbound domain missing',
        ]));

        return $this->status('inbound', 'Inbound', HealthStatus::Warn, implode(', ', $missing));
    }

    private function scheduler(): HealthStatus
    {
        $seen = $this->heartbeat(SystemHeartbeat::Scheduler);
        $age = $this->ageSeconds($seen?->recorded_at);

        if ($seen === null || $age === null || $age > self::FailAfterSeconds) {
            $summary = $seen === null
                ? 'Scheduler last run: never'
                : 'Scheduler last run: '.$this->formatEastern($seen->recorded_at).' (over 10 minutes ago)';

            return $this->status('scheduler', 'Scheduler', HealthStatus::Fail, $summary);
        }

        $summary = 'Scheduler last run: '.$this->formatEastern($seen->recorded_at);

        if ($age >= self::WarnAfterSeconds) {
            return $this->status('scheduler', 'Scheduler', HealthStatus::Warn, $summary.' (3–10 minutes ago)');
        }

        return $this->status('scheduler', 'Scheduler', HealthStatus::Ok, $summary);
    }

    private function queueWorker(): HealthStatus
    {
        $seen = $this->heartbeat(SystemHeartbeat::QueueWorker);
        $age = $this->ageSeconds($seen?->recorded_at);
        $pendingAge = $this->oldestPendingAgeSeconds();
        $stuck = $pendingAge !== null && $pendingAge > self::FailAfterSeconds;
        $stale = $age === null || $age > self::FailAfterSeconds;

        if ($stale || $stuck) {
            $summary = $seen === null || $age === null
                ? 'Worker last seen: never'
                : 'Worker last seen: '.$this->formatEastern($seen->recorded_at);

            if ($age !== null && $age > self::FailAfterSeconds) {
                $summary .= ' (over 10 minutes ago)';
            }

            if ($stuck) {
                $summary .= '. Oldest pending job is over 10 minutes old';
            }

            return $this->status('queue_worker', 'Queue worker', HealthStatus::Fail, $summary);
        }

        $summary = 'Worker last seen: '.$this->formatEastern($seen->recorded_at);

        if ($age >= self::WarnAfterSeconds) {
            return $this->status('queue_worker', 'Queue worker', HealthStatus::Warn, $summary.' (3–10 minutes ago)');
        }

        return $this->status('queue_worker', 'Queue worker', HealthStatus::Ok, $summary);
    }

    private function queueBacklog(): HealthStatus
    {
        $pending = $this->pendingCount();

        if ($pending > self::BacklogWarnCount) {
            return $this->status('queue_backlog', 'Queue backlog', HealthStatus::Warn, $pending.' pending');
        }

        return $this->status('queue_backlog', 'Queue backlog', HealthStatus::Ok, $pending.' pending');
    }

    private function failedJobs(): HealthStatus
    {
        $failed = $this->failedCount();

        if ($failed > 0) {
            return $this->status('failed_jobs', 'Failed jobs', HealthStatus::Warn, $failed.' failed');
        }

        return $this->status('failed_jobs', 'Failed jobs', HealthStatus::Ok, '0 failed');
    }

    private function nightlyReset(): HealthStatus
    {
        if (! config('demo.nightly_reset')) {
            return $this->status('nightly_reset', 'Nightly reset', HealthStatus::Ok, 'Nightly demo reset: off');
        }

        if (DestructiveCommandGuard::isProduction()) {
            return $this->status('nightly_reset', 'Nightly reset', HealthStatus::Fail, 'Nightly demo reset: ARMED');
        }

        return $this->status('nightly_reset', 'Nightly reset', HealthStatus::Warn, 'Nightly demo reset: ARMED');
    }

    private function database(): HealthStatus
    {
        try {
            DB::connection()->select('select 1 as ok');
        } catch (Throwable) {
            return $this->status('database', 'Database', HealthStatus::Fail, 'unreachable');
        }

        return $this->status('database', 'Database', HealthStatus::Ok, 'reachable');
    }

    /**
     * @return array{label: string, summary: string}
     */
    private function recordedSignal(string $label, string $key): array
    {
        $seen = $this->heartbeat($key);

        if ($seen === null) {
            return ['label' => $label, 'summary' => 'never'];
        }

        $summary = $this->formatEastern($seen->recorded_at);

        if (is_string($seen->status) && $seen->status !== '') {
            $summary .= ' ('.$seen->status.')';
        }

        $mailer = is_array($seen->meta) ? ($seen->meta['mailer'] ?? null) : null;

        if ($key === SystemHeartbeat::MailSent && is_string($mailer) && $mailer !== '') {
            $summary .= ', mailer '.$mailer;
        }

        return ['label' => $label, 'summary' => $summary];
    }

    private function heartbeat(string $key): ?SystemHeartbeat
    {
        try {
            return SystemHeartbeat::query()->where('key', $key)->first();
        } catch (Throwable) {
            return null;
        }
    }

    private function pendingCount(): int
    {
        try {
            return (int) DB::table('jobs')->whereNull('reserved_at')->count();
        } catch (Throwable) {
            return 0;
        }
    }

    private function failedCount(): int
    {
        try {
            return (int) DB::table('failed_jobs')->count();
        } catch (Throwable) {
            return 0;
        }
    }

    private function oldestPendingAgeSeconds(): ?int
    {
        try {
            $availableAt = DB::table('jobs')
                ->whereNull('reserved_at')
                ->where('available_at', '<=', now()->getTimestamp())
                ->min('available_at');
        } catch (Throwable) {
            return null;
        }

        if ($availableAt === null) {
            return null;
        }

        return now()->getTimestamp() - (int) $availableAt;
    }

    private function ageSeconds(?CarbonInterface $moment): ?int
    {
        if ($moment === null) {
            return null;
        }

        return now()->getTimestamp() - $moment->getTimestamp();
    }

    private function formatEastern(CarbonInterface $moment): string
    {
        return $moment->copy()->timezone(self::DisplayTimezone)->format('M j, Y g:i A T');
    }

    private function status(string $key, string $label, string $status, string $summary): HealthStatus
    {
        return new HealthStatus($key, $label, $status, $summary);
    }
}
