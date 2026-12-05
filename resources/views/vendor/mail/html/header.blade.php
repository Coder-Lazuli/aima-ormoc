@props(['url'])
<tr>
<td class="header">
<a href="{{ $url }}" style="display: inline-block;">
{{-- cid:aima-mark is the mark every system email carries inline (App\Mail\BrandedMail), unless MAIL_EMBED_LOGO is off. --}}
@if (config('mail.embed_logo'))<img src="cid:aima-mark" class="logo" width="40" height="40" alt="">@endif<span class="brand-name">{!! $slot !!}</span>
</a>
</td>
</tr>
