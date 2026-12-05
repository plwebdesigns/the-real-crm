<x-filament-panels::page>
    @if ($this->importId === null)
        @include('filament.lead-import.upload')
    @elseif ($this->step === 'done')
        @include('filament.lead-import.done')
    @else
        {{ $this->content }}
    @endif
</x-filament-panels::page>
