@php
    use App\Support\Ops\HealthReport;
    use App\Support\Ops\HealthStatus;

    $report = app(HealthReport::class);
    $checks = $report->checks();
    $signals = $report->recordedSignals();
@endphp

<x-filament::section
    heading="Checks"
    description="Times are Eastern (America/New_York)."
>
    <div style="overflow-x: auto;">
        <table style="width: 100%; border-collapse: collapse; text-align: left;">
            <thead>
                <tr>
                    <th scope="col" style="padding: 0.5rem 0.75rem 0.5rem 0;">Check</th>
                    <th scope="col" style="padding: 0.5rem 0.75rem;">Status</th>
                    <th scope="col" style="padding: 0.5rem 0 0.5rem 0.75rem;">Detail</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($checks as $check)
                    <tr>
                        <th scope="row" style="padding: 0.5rem 0.75rem 0.5rem 0; font-weight: 600;">{{ $check->label }}</th>
                        <td style="padding: 0.5rem 0.75rem;">
                            <x-filament::badge :color="match ($check->status) {
                                HealthStatus::Ok => 'success',
                                HealthStatus::Warn => 'warning',
                                HealthStatus::Fail => 'danger',
                                default => 'gray',
                            }">
                                {{ match ($check->status) {
                                    HealthStatus::Ok => 'OK',
                                    HealthStatus::Warn => 'WARN',
                                    HealthStatus::Fail => 'FAIL',
                                    default => strtoupper($check->status),
                                } }}
                            </x-filament::badge>
                        </td>
                        <td style="padding: 0.5rem 0 0.5rem 0.75rem;">{{ $check->summary }}</td>
                    </tr>
                @endforeach
                @foreach ($signals as $signal)
                    <tr>
                        <th scope="row" style="padding: 0.5rem 0.75rem 0.5rem 0; font-weight: 600;">{{ $signal['label'] }}</th>
                        <td style="padding: 0.5rem 0.75rem;">
                            <x-filament::badge color="gray">Info</x-filament::badge>
                        </td>
                        <td style="padding: 0.5rem 0 0.5rem 0.75rem;">{{ $signal['summary'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</x-filament::section>
