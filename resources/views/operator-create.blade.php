@extends('migration-layout')
@section('title', 'Create invitation')
@section('body-class', 'operator-ui')
@section('content')
<div class="operator-flow">
    <a class="back-link" href="{{ route('operator.index', absolute: false) }}">← Migrations</a>
    <div class="page-heading">
        <div>
            <h1>Create invitation</h1>
            <p>The recipient chooses their provider and source mailbox. You review the connected account before starting.</p>
        </div>
    </div>
    <section class="operator-card form-card" aria-label="Invitation details">
        @if ($enabled)
            <form method="post" action="{{ route('operator.create', absolute: false) }}">
                @csrf
                <div class="form-field">
                    <label for="migration-name">Migration name</label>
                    <input id="migration-name" name="name" type="text" required maxlength="120" value="{{ old('name') }}" placeholder="e.g. Acme mail migration" aria-describedby="name-hint">
                    <p id="name-hint" class="field-hint">Use a name that makes this request easy to find later.</p>
                    @error('name')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                </div>
                <div class="form-actions">
                    <button type="submit">Create invitation</button>
                    <a href="{{ route('operator.index', absolute: false) }}">Cancel</a>
                </div>
            </form>
        @else
            <p>Invitation creation is unavailable. Check the staging Google and manual start settings.</p>
        @endif
    </section>
</div>
@endsection
