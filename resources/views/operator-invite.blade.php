@extends('migration-layout')
@section('title', 'New migration invite')
@section('content')
<h1>Google test invitation created</h1>
<p>Copy the iframe URL into the assigned client’s SuiteDash page. Both URLs grant access to this test request and expire in seven days.</p>
<label>SuiteDash iframe URL <input type="url" readonly value="{{ $embed }}"></label>
<label>Direct invitation URL <input type="url" readonly value="{{ $invite }}"></label>
<p><a href="{{ route('operator.index', absolute: false) }}">Back to migration operator</a></p>
@endsection
