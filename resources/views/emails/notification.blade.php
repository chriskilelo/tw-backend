<x-mail::message>
{{ $message }}

@if($link)
<x-mail::button :url="$link">
View in TradeWatch
</x-mail::button>
@endif

Regards,<br>
{{ config('app.name') }}<br>
{{ config('app.organisation') }}
</x-mail::message>
