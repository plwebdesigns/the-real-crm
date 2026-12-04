<x-mail::message>
# {{ $title }}

{{ $body }}

<x-mail::button :url="$url">
View {{ $leadName }}
</x-mail::button>

Thanks,<br>
{{ config('app.company_name') ?: config('app.name') }}
</x-mail::message>
