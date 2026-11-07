@extends('migration-layout')
@section('title', 'Invitation links')
@section('body-class', 'operator-ui')
@section('content')
<div class="operator-flow">
    <a class="back-link" href="{{ route('operator.index', absolute: false) }}">← Migrations</a>
    <div class="page-heading">
        <div>
            <h1>{{ $name }}</h1>
            <p>Share an invitation link so the recipient can authorize their mailbox.</p>
        </div>
    </div>
    <section class="operator-card form-card" aria-labelledby="invitation-links">
        <h2 id="invitation-links">Invitation links</h2>
        <p><strong>Source mailbox:</strong> {{ $sourceEmail ?? 'Chosen by the recipient during authorization' }}</p>
        <div class="form-field">
            <label for="invite-url">Direct invitation URL</label>
            <p class="field-hint">Send this link to the recipient.</p>
            <div class="copy-field">
                <input id="invite-url" type="url" readonly value="{{ $invite }}">
                <button type="button" data-copy="invite-url">Copy direct URL</button>
            </div>
        </div>
        <div class="form-field">
            <label for="embed-url">SuiteDash iframe URL</label>
            <p class="field-hint">Use this link in the portal’s iframe block.</p>
            <div class="copy-field">
                <input id="embed-url" type="url" readonly value="{{ $embed }}">
                <button type="button" data-copy="embed-url">Copy iframe URL</button>
            </div>
        </div>
        <p class="field-hint">Both links expire seven days after the invitation was created.</p>
        <p id="copy-status" role="status"></p>
    </section>
</div>
<script src="/operator-links.js" defer></script>
@endsection
