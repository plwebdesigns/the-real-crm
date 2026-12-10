<?php

namespace App\Http\Controllers;

use App\Enums\LeadImportStatus;
use App\Models\LeadImport;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\LeadImportReport;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LeadImportErrorReportController extends Controller
{
    public function __invoke(Request $request, int $leadImport, LeadImportReport $report): StreamedResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $import = LeadImport::query()->visibleTo($user)->find($leadImport);
        abort_unless($import instanceof LeadImport, 404);
        abort_unless($import->status !== LeadImportStatus::Draft, 404);

        $filename = pathinfo($import->original_filename, PATHINFO_FILENAME).'-results.csv';
        $csv = $report->csv($import);

        app(AuditLogger::class)->export('import_error_report', max(0, substr_count($csv, "\n") - 1), [
            'lead_import_id' => $import->id,
        ], $import, $import->location_id);

        return response()->streamDownload(function () use ($csv): void {
            echo $csv;
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }
}
