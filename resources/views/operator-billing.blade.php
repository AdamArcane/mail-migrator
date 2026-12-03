@extends('operator-layout')
@section('title', 'Billing')
@section('content')
<div class="operator-flow">
    <div class="page-heading"><h1>Billing</h1></div>
    <section class="operator-card form-card">
        <h2>Mailbox credits</h2>
        <p><strong>{{ max(0, $balance) }}</strong> available</p>
        <p>One credit is used when a worker starts a mailbox migration. Preflight is free. Resuming, retrying or verifying the same migration uses the original credit.</p>
        @if($balance < 0)
            <p class="notice notice-action">A payment was placed on hold after credits were used. Your credit balance is {{ $balance }}.</p>
        @endif
        @if(request('checkout') === 'returned')
            <p role="status">Credits appear here after Stripe confirms your payment.</p>
        @endif
        @error('checkout')<p role="alert">{{ $message }}</p>@enderror
        @if($checkoutAvailable)
            <form method="post" action="{{ route('admin.billing.checkout', absolute: false) }}">
                @csrf
                <button class="button" type="submit">Buy {{ $packSize }} {{ $packSize === 1 ? 'credit' : 'credits' }}</button>
            </form>
        @else
            <p>Checkout is currently unavailable. Contact your hosting provider for billing help.</p>
        @endif
    </section>
    @if($orders->isNotEmpty())
        <section class="operator-card form-card">
            <h2>Recent purchases</h2>
            <table>
                <thead><tr><th scope="col">Date</th><th scope="col">Credits</th><th scope="col">Status</th></tr></thead>
                <tbody>
                    @foreach($orders as $order)
                        <tr><td><x-display-date :value="$order->paid_at" /></td><td>{{ $order->credits }}</td><td>{{ $order->hold_reason ? 'On hold' : 'Paid' }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    @endif
</div>
@endsection
