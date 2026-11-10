@extends('operator-layout')
@section('title', 'Mailboxes')
@section('body-class', 'operator-ui')
@section('content')
<div class="operator-flow">
    <div class="page-heading">
        <div><h1>Mailboxes</h1><p>Reuse saved accounts as migration sources or destinations.</p></div>
        @if ($mailboxesAvailable)
            <a class="button" href="{{ route('operator.mailbox.saved', absolute: false) }}">Add a mailbox</a>
        @endif
    </div>
    @if (session('operator_notice'))
        <p class="notice notice-success" role="status">{{ session('operator_notice') }}</p>
    @endif
    <section class="operator-card form-card" aria-labelledby="mailboxes-heading">
        <h2 id="mailboxes-heading">Saved mailboxes</h2>
        @if ($saved->isEmpty())
            <p>No mailboxes saved yet.</p>
        @else
            <ul>
                @foreach ($saved as $account)
                    <li>
                        <strong>{{ $account->login }}</strong> · {{ $account->host }} · {{ $account->provider === 'imap' ? strtoupper($account->security) : $account->label }}
                        @if ($account->reconnect) <strong>Reconnect required</strong> @endif
                        @if ($mailboxesAvailable)
                            <a href="{{ route('operator.mailbox.saved', ['id' => $account->id], false) }}">{{ $account->reconnect ? 'Reconnect' : 'Update connection' }}</a>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
        @unless ($mailboxesAvailable)
            <h2>Add a destination</h2>
            <form method="post" action="{{ route('operator.destinations.save', absolute: false) }}">
                @csrf
                @include('destination-fields', ['required' => true])
                <div class="form-actions"><button type="submit">Save destination</button></div>
            </form>
        @endunless
    </section>
</div>
@endsection
