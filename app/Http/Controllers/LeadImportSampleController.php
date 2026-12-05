<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class LeadImportSampleController extends Controller
{
    /**
     * @var list<string>
     */
    public const array FILES = [
        'the-real-crm-leads.csv',
        'follow-up-boss-all-columns-sample.csv',
        'boldtrail-kvcore-sample.csv',
    ];

    public function __invoke(Request $request, string $sample): BinaryFileResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->can('import', Lead::class), 403);
        abort_unless(in_array($sample, self::FILES, true), 404);

        $path = base_path('docs/imports/'.$sample);
        abort_unless(is_file($path), 404);

        return response()->download($path, $sample, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }
}
