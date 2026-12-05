<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $emailSubject }}</title>
</head>
<body>
    <p>{!! nl2br(e($emailBody)) !!}</p>
    <p>
        {{ $lead->office?->name }}<br>
        @if (filled($lead->office?->address))
            {!! nl2br(e($lead->office->address)) !!}<br>
        @endif
    </p>
    <p><a href="{{ $lead->unsubscribeUrl() }}">Unsubscribe</a></p>
</body>
</html>
