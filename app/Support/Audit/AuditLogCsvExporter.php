<?php

namespace App\Support\Audit;

use App\Enums\AuditEvent;
use App\Models\AuditLog;
use App\Models\Location;
use App\Support\CsvFormula;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AuditLogCsvExporter
{
    public function __construct(private AuditLogger $logger) {}

    /**
     * @param  Builder<AuditLog>  $query
     */
    public function download(Builder $query): StreamedResponse
    {
        $cap = max(1, (int) config('audit.export_row_cap'));
        $exportQuery = clone $query;
        $maxId = (clone $exportQuery)->max('audit_logs.id');

        if ($maxId !== null) {
            $exportQuery->where('audit_logs.id', '<=', $maxId);
        }

        $total = (clone $exportQuery)->count();
        $rowCount = min($total, $cap);

        $this->logger->export(
            type: 'audit_log',
            rowCount: $rowCount,
            filters: [
                'capped' => $total > $cap,
                'matched' => $total,
            ],
        );

        $filename = 'audit-log-'.now()->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($exportQuery, $cap): void {
            $handle = fopen('php://output', 'w');

            if ($handle === false) {
                return;
            }

            fputcsv($handle, [
                'Time',
                'Actor',
                'Role',
                'Event',
                'Record type',
                'Record',
                'Office',
                'Channel',
                'Token',
                'IP address',
                'Batch',
                'Changes',
            ]);

            $written = 0;

            foreach ($exportQuery->reorder()->orderBy('id')->with('location')->lazy(500) as $log) {
                if (! $log instanceof AuditLog) {
                    continue;
                }

                if ($written >= $cap) {
                    break;
                }

                fputcsv($handle, CsvFormula::row([
                    $log->occurred_at?->timezone(config('app.timezone'))->toDateTimeString(),
                    $log->actor_name,
                    $log->actor_role,
                    $log->event instanceof AuditEvent ? $log->event->value : $log->event,
                    $log->subject_type,
                    $log->subject_label,
                    $log->location instanceof Location ? $log->location->name : ($log->location_id === null ? 'Firm' : ''),
                    $log->channel?->value,
                    $log->token_name,
                    $log->ip_address,
                    $log->batch_id,
                    $log->changes === null ? '' : json_encode($log->changes),
                ]));

                $written++;
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }
}
