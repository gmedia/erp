<x-mail::message>
    {{-- Markdown body: 4+ leading spaces render as a code block, so it must stay unindented. --}}
    {{-- blade-formatter-disable --}}
# SMTP Test Successful

This email confirms that your SMTP configurations on {{ config('app.name') }} are working correctly.

Thanks,<br>
{{ config('app.name') }}
{{-- blade-formatter-enable --}}
</x-mail::message>
