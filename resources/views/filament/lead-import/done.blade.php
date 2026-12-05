@php
    $import = $this->currentImport();
@endphp

<div wire:poll.5s style="display: grid; gap: 0.75rem; max-width: 40rem;">
    @if ($import instanceof \App\Models\LeadImport)
        <p>
            {{ $import->original_filename }} is {{ $import->status->getLabel() }}.
            {{ $import->created_count }} created,
            {{ $import->updated_count }} updated,
            {{ $import->skipped_count }} skipped,
            {{ $import->failed_count }} failed.
        </p>

        @if (is_string($import->error_message) && $import->error_message !== '')
            <p>{{ $import->error_message }}</p>
        @endif

        @if (($import->options['round_robin_unassigned'] ?? false) === true)
            <p>No eligible agent was available for round-robin, so new leads were left unassigned.</p>
        @endif

        <p>
            <a href="{{ \App\Filament\Resources\LeadImports\LeadImportResource::getUrl('view', ['record' => $import], isAbsolute: false) }}">Open this import</a>
        </p>
    @endif
</div>
