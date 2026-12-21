@extends('auth.base')

@section('content')
@php
    // An app with a single return address may leave it out of the request.
    $returnsTo = $request->query('redirect_uri') ?? $client->redirect_uris[0];
    $onThisComputer = \App\Mcp\Auth\ClientMetadata::isLoopback($returnsTo);
@endphp
<p class="mb-1em"><b>{{ $client->name }}</b> wants to read and change your books and notes in Bookworm.</p>
<p class="mb-1em">You are signed in as <b>{{ $user->email }}</b>. You will be sent back to <b>{{ $onThisComputer ? 'this computer' : parse_url($returnsTo, PHP_URL_HOST) }}</b>.</p>
@if ($onThisComputer)
    <p class="mb-1em" style="color: #a15c00">Allow this only if you just started connecting {{ $client->name }} on this computer.</p>
@endif
<p class="mb-1em">You can disconnect it later from Connect AI Apps.</p>
<div class="d-f" style="gap: 0.5em">
    <form method="POST" action="{{ route('passport.authorizations.approve') }}">
        @csrf
        <input type="hidden" name="auth_token" value="{{ $authToken }}">
        <button>Allow</button>
    </form>
    <form method="POST" action="{{ route('passport.authorizations.deny') }}">
        @csrf
        @method('DELETE')
        <input type="hidden" name="auth_token" value="{{ $authToken }}">
        <button class="secondary">Deny</button>
    </form>
</div>
@endsection
