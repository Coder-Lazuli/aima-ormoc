<x-mail::message>
# {{ $firstPassword ? 'Set your password' : 'Reset your password' }}

Hello{{ $firstName ? ' '.$firstName : '' }},

@if($firstPassword)
An Aima Ormoc account was set up for you. Choose a password to start using it.
@else
We received a request to reset the password of your Aima Ormoc account.
@endif

<x-mail::button :url="$url">{{ $firstPassword ? 'Set password' : 'Reset password' }}</x-mail::button>

The link works once and expires on {{ $expires }}.

If you did not ask for this, you can ignore this message. Your password stays as it is.

<x-slot:subcopy>
If the button does not work, copy this address into your browser: [{{ $url }}]({{ $url }})
</x-slot:subcopy>
</x-mail::message>
