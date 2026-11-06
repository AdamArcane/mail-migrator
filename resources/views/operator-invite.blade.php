@extends('migration-layout')
@section('title', 'Migration invitation links')
@section('content')
<h1>{{ $name }}</h1>
<h2>Invitation links</h2>
<p>Copy the iframe URL into the assigned client’s SuiteDash page. Both URLs grant access to this test request and expire in seven days.</p>
<label for="embed-url">SuiteDash iframe URL</label>
<input id="embed-url" type="url" readonly value="{{ $embed }}">
<p><button type="button" data-copy="embed-url">Copy iframe URL</button></p>
<label for="invite-url">Direct invitation URL</label>
<input id="invite-url" type="url" readonly value="{{ $invite }}">
<p><button type="button" data-copy="invite-url">Copy direct URL</button></p>
<p id="copy-status" role="status"></p>
<script src="/operator-links.js" defer></script>
<p><a href="{{ route('operator.index', absolute: false) }}">Back to migration operator</a></p>
@endsection
