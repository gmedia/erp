<x-mail::message>
    {{-- Markdown body: 4+ leading spaces render as a code block, so it must stay unindented. --}}
    {{-- blade-formatter-disable --}}
# {{ $title }}

{{ $body }}

<x-mail::button :url="$url">
Open in ERP
</x-mail::button>

Thanks,<br>
{{ $companyName }}
{{-- blade-formatter-enable --}}
</x-mail::message>
