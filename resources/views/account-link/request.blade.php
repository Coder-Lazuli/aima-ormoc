@extends('account-link.layout')

@section('title', 'Forgot your password')

@section('content')
    <h1>Forgot your password</h1>
    <p class="muted">Forgot your password, or never set one? Enter the email or mobile number on your account. An email gets a link; a mobile number gets a 6-digit code by text, which you type on the next page.</p>

    @if ($sent)
        <div class="notice" role="status">If this email belongs to an account that can use a link, we have sent one. Delivery may take a few minutes. Check your email inbox and spam folder. If nothing arrives, contact your blood service facility before asking again.</div>
    @endif

    <form method="POST" action="{{ route('account-link.request.submit') }}" data-pending-label="Sending…">
        @csrf
        @if ($panel)<input type="hidden" name="panel" value="{{ $panel }}">@endif

        <div class="field">
            <label for="contact">Email or mobile number</label>
            <input id="contact" name="contact" type="text" autocomplete="username" placeholder="name@example.com or +63 912 345 6789" value="{{ old('contact') }}" required autofocus>
            @error('contact')<div class="error">{{ $message }}</div>@enderror
        </div>

        <button type="submit">Next</button>
        <p class="muted form-status" role="status" aria-live="polite" aria-atomic="true"></p>
    </form>

    @if ($signInUrl)
        <p style="margin-top: 1rem;"><a href="{{ $signInUrl }}">Back to sign in</a></p>
    @endif

    <p class="muted" style="margin-top: 1rem;">No link or code arriving, or cannot use this contact? Contact your blood service facility.</p>
@endsection
