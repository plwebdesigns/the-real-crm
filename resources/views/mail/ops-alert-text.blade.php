Background job failed: {{ $jobName }}

{{ $jobName }} failed on the {{ $queue }} queue at {{ $failedAt }}.
@if ($skipped > 0)
and {{ $skipped }} more
@endif

System status: {{ $statusUrl }}
