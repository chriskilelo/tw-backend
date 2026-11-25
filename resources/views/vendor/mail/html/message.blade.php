<x-mail::layout>
{{-- Header --}}
<x-slot:header>
<x-mail::header :url="config('app.frontend_url')" />
</x-slot:header>

{{-- Body --}}
{!! $slot !!}

{{-- Subcopy --}}
@isset($subcopy)
<x-slot:subcopy>
<x-mail::subcopy>
{!! $subcopy !!}
</x-mail::subcopy>
</x-slot:subcopy>
@endisset

{{-- Footer --}}
<x-slot:footer>
<x-mail::footer>
{{ config('app.name') }} · {{ config('app.organisation') }}<br>
This is an automated message from {{ config('app.name') }}. Please don't reply to it.<br>
© {{ date('Y') }} {{ config('app.organisation') }}
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
