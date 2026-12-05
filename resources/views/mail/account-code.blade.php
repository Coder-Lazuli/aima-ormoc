<x-mail::message>
# {{ $firstPassword ? 'Your code to set your password' : 'Your code to reset your password' }}

Hello{{ $firstName ? ' '.$firstName : '' }},

@if($firstPassword)
An Aima Ormoc account was set up for you. Enter this code in the app to choose a password.
@else
We received a request from the Aima Ormoc app to reset the password of your account. Enter this code in the app to continue.
@endif

<x-mail::panel>
**{{ $code }}**
</x-mail::panel>

The code works once and expires on {{ $expires }}. Do not share it with anyone.

If you did not ask for this, you can ignore this message. Your password stays as it is.
</x-mail::message>
