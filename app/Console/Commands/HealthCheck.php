<?php

namespace App\Console\Commands;

use App\Support\Ops\HealthReport;
use App\Support\Ops\HealthStatus;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('app:health {--json : Output the checks as JSON}')]
#[Description('Show whether mail, the queue, and the scheduler are healthy')]
class HealthCheck extends Command
{
    public function handle(HealthReport $report): int
    {
        $checks = $report->checks();
        $failed = $report->failed($checks);

        if ($this->option('json')) {
            $this->output->writeln((string) json_encode([
                'ok' => ! $failed,
                'checks' => array_map(
                    fn (HealthStatus $check): array => $check->toArray(),
                    $checks,
                ),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $failed ? self::FAILURE : self::SUCCESS;
        }

        $this->table(
            ['Check', 'Status', 'Detail'],
            array_map(fn (HealthStatus $check): array => [
                $check->label,
                $this->statusLabel($check->status),
                $check->summary,
            ], $checks),
        );

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function statusLabel(string $status): string
    {
        return match ($status) {
            HealthStatus::Ok => 'OK',
            HealthStatus::Warn => 'WARN',
            HealthStatus::Fail => 'FAIL',
            default => strtoupper($status),
        };
    }
}
