<?php

namespace App\Http\Controllers;

use App\Enums\LeadImportStatus;
use App\Filament\Pages\ImportLeads;
use App\Models\Lead;
use App\Models\LeadImport;
use App\Models\Location;
use App\Models\User;
use App\Support\CsvImportException;
use App\Support\CsvTableReader;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

class StoreLeadImportController extends Controller
{
    public function __invoke(Request $request, CsvTableReader $reader): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->can('import', Lead::class), 403);

        $validated = $request->validate([
            'file' => ['required', 'file', 'extensions:csv', 'max:10240'],
            'delimiter' => ['nullable', 'in:auto,comma,semicolon,tab'],
            'location_id' => ['nullable', 'integer'],
        ]);

        $location = $this->location($user, $validated['location_id'] ?? null);
        abort_unless($user->can('import', [Lead::class, $location]), 404);

        $file = $validated['file'];

        if (! $file instanceof UploadedFile) {
            throw ValidationException::withMessages([
                'file' => 'Choose a CSV file.',
            ]);
        }

        $delimiter = match ($validated['delimiter'] ?? 'auto') {
            'comma' => ',',
            'semicolon' => ';',
            'tab' => "\t",
            default => null,
        };

        $contents = file_get_contents($file->getRealPath() ?: '');

        if (! is_string($contents)) {
            throw ValidationException::withMessages([
                'file' => 'The file could not be read.',
            ]);
        }

        try {
            $parsed = $reader->parseString($contents, $delimiter);
        } catch (CsvImportException $exception) {
            throw ValidationException::withMessages([
                'file' => $exception->getMessage(),
            ]);
        }

        $path = $file->store('lead-imports', 'local');

        if (! is_string($path)) {
            throw ValidationException::withMessages([
                'file' => 'The file could not be stored.',
            ]);
        }

        $import = LeadImport::query()->create([
            'location_id' => $location->id,
            'user_id' => $user->id,
            'original_filename' => basename($file->getClientOriginalName()),
            'stored_path' => $path,
            'delimiter' => $parsed->delimiter,
            'status' => LeadImportStatus::Draft,
            'options' => [
                'headers' => $parsed->headers,
            ],
            'total_rows' => count($parsed->rows),
        ]);

        return redirect()->to(ImportLeads::getUrl(['import' => $import->id], isAbsolute: false));
    }

    private function location(User $user, mixed $locationId): Location
    {
        if ($user->isOfficeManager()) {
            $location = $user->location;
            abort_unless($location instanceof Location, 403);

            return $location;
        }

        if (! is_numeric($locationId)) {
            throw ValidationException::withMessages([
                'location_id' => 'Choose an office.',
            ]);
        }

        $location = Location::query()->find((int) $locationId);
        abort_unless($location instanceof Location, 404);

        return $location;
    }
}
