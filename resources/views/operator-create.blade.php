@extends('operator-layout')
@section('title', 'New migration')
@section('body-class', 'operator-ui')
@section('content')
<div class="operator-flow">
    <div class="page-heading"><h1>New migration</h1></div>
    <section class="operator-card form-card" aria-label="Migration details">
        @if ($enabled)
            <form method="post" action="{{ route('operator.create', absolute: false) }}">
                @csrf
                <div class="form-field">
                    <label for="migration-name">Migration name</label>
                    <input id="migration-name" name="name" type="text" required maxlength="120" value="{{ old('name') }}" placeholder="e.g. Acme mail migration">
                    @error('name')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                </div>
                <fieldset class="form-field source-options">
                    <legend>Where is the source mailbox?</legend>
                    @if ($mailboxesAvailable)
                        <div class="source-option">
                            <label class="source-option-label">
                                <input type="radio" name="source_mode" value="saved" required @disabled($saved->isEmpty()) @checked($saved->isNotEmpty() && old('source_mode') === 'saved')>
                                <span>
                                    Use a saved mailbox
                                    @if ($saved->isEmpty())
                                        <span class="field-hint">Mailboxes you save will appear here.</span>
                                    @endif
                                </span>
                            </label>
                            @if ($saved->isNotEmpty())
                                <div class="source-option-fields">
                                    <label for="source-mailbox" class="visually-hidden">Saved source mailbox</label>
                                    <select id="source-mailbox" name="source_mailbox">
                                        <option value="">Choose a saved mailbox</option>
                                        @foreach ($saved as $account)
                                            <option value="{{ $account->id }}" @disabled($account->reconnect) @selected((string) old('source_mailbox') === (string) $account->id)>{{ isset($account->display_name) ? $account->display_name.' · ' : '' }}{{ $account->login }} · {{ $account->host }}{{ $account->security === 'starttls' ? ' · STARTTLS' : '' }}{{ ($account->provider ?? 'imap') !== 'imap' ? ' · '.$account->label : '' }}{{ $account->reconnect ? ' · Reconnect required' : '' }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            @endif
                            @error('source_mailbox')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                        </div>
                        <div class="source-option">
                            <label class="source-option-label">
                                <input type="radio" name="source_mode" value="new" required @checked(old('source_mode') === 'new')>
                                <span>Enter a new mailbox</span>
                            </label>
                        </div>
                    @endif
                    <div class="source-option">
                        <label class="source-option-label">
                            <input type="radio" name="source_mode" value="invite" required @checked(! $mailboxesAvailable || old('source_mode') === 'invite')>
                            <span>
                                Request access from the recipient
                                <span class="field-hint">Generate a link so the recipient can connect their own mailbox.</span>
                            </span>
                        </label>
                    </div>
                    @error('source_mode')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                </fieldset>
                <div class="form-actions">
                    <button type="submit">Continue</button>
                    <a href="{{ route('operator.index', absolute: false) }}">Cancel</a>
                </div>
            </form>
        @else
            <p>Migration creation is unavailable. Check the provider and manual start configuration.</p>
        @endif
    </section>
</div>
@endsection
