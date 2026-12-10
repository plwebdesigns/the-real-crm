<?php

namespace App\Http\Controllers;

use App\Models\Sale;
use App\Models\SaleDocument;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SaleDocumentController extends Controller
{
    public function __invoke(Request $request, Sale $sale, SaleDocument $document): StreamedResponse
    {
        $user = $request->user();

        abort_unless($user instanceof User && $user->can('view', $sale), 404);

        app(AuditLogger::class)->export('sale_document', 1, [
            'document_id' => $document->id,
            'filename' => $document->original_name,
        ], $sale, $sale->location_id);

        return $document->fileResponse();
    }
}
