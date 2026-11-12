@extends('operator-layout')
@section('title', 'Mailboxes')
@section('body-class', 'operator-ui')
@section('content')
<div class="operator-flow mailboxes-flow">
    <div class="page-heading">
        <div><h1>Mailboxes</h1><p>Reuse saved accounts as migration sources or destinations.</p></div>
        @if ($mailboxesAvailable)
            <a class="button icon-label" href="{{ route('operator.mailbox.saved', absolute: false) }}"><x-tabler-icon name="plus" />Add a mailbox</a>
        @endif
    </div>
    @if (session('operator_notice'))
        <p class="notice notice-success" role="status">{{ session('operator_notice') }}</p>
    @endif
    <div class="operator-card table-wrap">
        @if ($saved->isEmpty())
            <div class="empty-state"><p>No mailboxes saved yet.</p></div>
        @else
            <table class="mailboxes-table" aria-label="Saved mailboxes">
                <thead>
                    <tr>
                        <th scope="col">Mailbox</th>
                        <th scope="col">Server</th>
                        <th scope="col">Connection</th>
                        <th scope="col" class="mailbox-actions-heading">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($saved as $account)
                        <tr>
                            <th scope="row">
                                @if ($mailboxesAvailable)
                                    <a href="{{ route('operator.mailbox.saved', ['id' => $account->id], false) }}">{{ $account->display_name ?? $account->login }}</a>
                                @else
                                    {{ $account->display_name ?? $account->login }}
                                @endif
                                @if (isset($account->display_name))
                                    <span class="field-hint">{{ $account->login }}</span>
                                @endif
                            </th>
                            <td>{{ $account->host }}</td>
                            <td>
                                {{ $account->label }}
                                @if ($account->reconnect)
                                    <div><span class="status-pill status-pill--attention">Reconnect required</span></div>
                                @endif
                            </td>
                            <td class="mailbox-actions-cell">
                                <div class="mailbox-actions">
                                    <a class="mailbox-delete-action" href="{{ route('operator.destinations.delete.form', ['id' => $account->id], false) }}"
                                        data-modal-open data-modal-title="Delete saved mailbox" title="Delete saved mailbox" aria-label="Delete {{ $account->login }} on {{ $account->host }}">
                                        <x-tabler-icon name="trash" />
                                    </a>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>
    @unless ($mailboxesAvailable)
        <section class="operator-card form-card settings-section">
            <h2>Add a destination</h2>
            <form method="post" action="{{ route('operator.destinations.save', absolute: false) }}">
                @csrf
                @include('destination-fields', ['required' => true])
                <div class="form-actions"><button type="submit">Save destination</button></div>
            </form>
        </section>
    @endunless
</div>
@endsection
