@extends('auth.base')

@section('content')
<p class="mb-1em"><b>This app cannot connect to Bookworm.</b></p>
<p>{{ $reason }}</p>
@endsection
