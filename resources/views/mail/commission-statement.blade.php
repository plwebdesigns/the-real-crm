<x-mail::message>
# Commission statement

Hi {{ $agentName }},

Your commission statement for **{{ $periodLabel }}** ({{ $periodDescription }}) is attached as a CSV.

- Closed sales: {{ $saleCount }}
- Gross commission: ${{ number_format((float) $gross, 2) }}
- Brokerage fees: ${{ number_format((float) $fee, 2) }}
- Net commission: ${{ number_format((float) $net, 2) }}

Thanks,<br>
{{ config('app.company_name') ?: config('app.name') }}
</x-mail::message>
