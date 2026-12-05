@extends('account-link.layout')

@section('title', $firstPassword ? 'Set your password' : 'Choose a new password')

@section('content')
    @if ($firstPassword)
        <h1>Set your password</h1>
        <p class="muted">Welcome, {{ $name }}. Choose a password for your account. Nobody else will ever know it.</p>
    @else
        <h1>Choose a new password</h1>
        <p class="muted">For the account of {{ $name }}.</p>
    @endif

    @if ($contact)
        <p class="muted">Sent to {{ $contact }}.</p>
    @endif

    <form method="POST" action="{{ $action }}" data-pending-label="{{ $firstPassword ? 'Setting password…' : 'Changing password…' }}">
        @csrf

        <div class="field">
            <label for="password">New password</label>
            <input id="password" name="password" type="password" autocomplete="new-password" required minlength="10" autofocus>
            @error('password')<div class="error">{{ $message }}</div>@enderror
            <div class="muted">At least 10 characters, with letters, numbers and symbols.</div>
        </div>

        <div class="field">
            <label for="password_confirmation">Repeat the password</label>
            <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" required minlength="10">
        </div>

        <button type="submit">{{ $firstPassword ? 'Set my password' : 'Change my password' }}</button>
        <p class="muted form-status" role="status" aria-live="polite" aria-atomic="true"></p>
    </form>
@endsection
