<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LeadDocumentController extends Controller
{
    public function __invoke(Request $request, Lead $lead, LeadDocument $document): StreamedResponse
    {
        $user = $request->user();

        abort_unless($user instanceof User && $user->can('view', $lead), 404);

        app(AuditLogger::class)->export('lead_document', 1, [
            'document_id' => $document->id,
            'filename' => $document->original_name,
        ], $lead, $lead->location_id);

        return $document->fileResponse();
    }
}
