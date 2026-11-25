@props(['url'])
{{-- TradeWatch header: the crest (embedded by App\Mail\Concerns\EmbedsCrest) above the name and organisation. --}}
<tr>
<td class="header">
<a href="{{ $url }}" class="brand">
<img src="cid:tw-crest" class="logo" width="64" height="60" alt="Republic of Kenya coat of arms">
<span class="brand-name">{{ config('app.name') }}</span>
<span class="brand-organisation">{{ config('app.organisation') }}</span>
</a>
</td>
</tr>
