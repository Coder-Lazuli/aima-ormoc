@extends('account-link.layout')

@section('title', 'Link not valid')

@section('content')
    <h1>This link can't be used</h1>

    <p>It may have expired, already been used, or been replaced by a newer one.
        A link to someone with no password yet lasts {{ config('account-links.activation_hours') }} hours, and otherwise {{ config('account-links.reset_minutes') }} minutes.
    </p>

    <p><a class="button" href="{{ route('account-link.request') }}">Get a new link</a></p>

    <p class="muted">If nothing arrives, contact your blood service facility.</p>
@endsection
