<x-mail::message>
# Activate Your TradeWatch Account

An administrator has created a TradeWatch account for you.

<x-mail::button :url="$activationUrl">
Activate Account
</x-mail::button>

Use this link to set your password and activate your account. It expires in {{ $expiresInHours }} hours; after that, ask your administrator to send a new one. If you were not expecting this invitation, no further action is required.

Regards,<br>
@if($createdBy)
{{ $createdBy }}<br>
@endif
{{ config('app.name') }}<br>
{{ config('app.organisation') }}
</x-mail::message>
