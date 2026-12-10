Background job failed: {{ $jobName }}

@php
    $sentence = $jobName.' failed on the '.$queue.' queue at '.$failedAt;

    if ($skipped > 0) {
        $sentence .= ', and '.$skipped.' more';
    }

    $sentence .= '.';
@endphp
{{ $sentence }}

System status: {{ $statusUrl }}
