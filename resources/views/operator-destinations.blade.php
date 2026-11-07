@extends('migration-layout')
@section('title', 'Destinations')
@section('body-class', 'operator-ui')
@section('content')
<div class="operator-flow">
    <a class="back-link" href="{{ route('operator.index', absolute: false) }}">← Migrations</a>
    <div class="page-heading">
        <div>
            <h1>Destinations</h1>
            <p>Save IMAP servers and accounts for reuse in migration setup.</p>
        </div>
    </div>
    @if (session('operator_notice'))
        <p class="notice notice-success" role="status">{{ session('operator_notice') }}</p>
    @endif
    <section class="operator-card form-card" aria-labelledby="destinations-heading">
        <h2 id="destinations-heading">Saved destinations</h2>
        @if ($saved->isEmpty())
            <p>No destinations saved yet.</p>
        @else
            <ul>
                @foreach ($saved as $account)
                    <li><strong>{{ $account->login }}</strong> · {{ $account->host }}</li>
                @endforeach
            </ul>
        @endif
        <h2 id="add-destination-heading">Add a destination</h2>
        <p class="field-hint">Saving an existing server and account updates its password for future migrations.</p>
        <form method="post" aria-labelledby="add-destination-heading" action="{{ route('operator.destinations.save', absolute: false) }}">
            @csrf
            @include('destination-fields', ['required' => true])
            <div class="form-actions"><button type="submit">Save destination</button></div>
        </form>
    </section>
</div>
@endsection
