@php
    use App\Support\Ops\HealthStatus;
@endphp

<div class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
    <div class="border-b border-gray-200 px-6 py-4 dark:border-white/10">
        <h2 class="text-base font-semibold text-gray-950 dark:text-white">Checks</h2>
        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Times are Eastern (America/New_York).</p>
    </div>

    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="text-left text-gray-500 dark:text-gray-400">
                <tr>
                    <th class="px-6 py-3 font-medium" scope="col">Check</th>
                    <th class="px-6 py-3 font-medium" scope="col">Status</th>
                    <th class="px-6 py-3 font-medium" scope="col">Detail</th>
                </tr>
            </thead>
            <tbody>
                @foreach (app(\App\Support\Ops\HealthReport::class)->checks() as $check)
                    <tr class="border-t border-gray-100 dark:border-white/5">
                        <th class="px-6 py-3 text-left font-medium text-gray-950 dark:text-white" scope="row">{{ $check->label }}</th>
                        <td class="px-6 py-3">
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
                        <td class="px-6 py-3 text-gray-700 dark:text-gray-200">{{ $check->summary }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
