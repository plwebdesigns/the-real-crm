{{ $emailBody }}

{{ $lead->office?->name }}
@if (filled($lead->office?->address))
{{ $lead->office->address }}
@endif

Unsubscribe: {{ $lead->unsubscribeUrl() }}
