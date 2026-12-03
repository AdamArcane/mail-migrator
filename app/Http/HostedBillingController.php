<?php

namespace App\Http;

use App\Support\HostedCredits;
use App\Support\HostedWorkspace;
use App\Support\StripeCreditCheckout;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class HostedBillingController
{
    public function index()
    {
        abort_unless(HostedWorkspace::enabled(), 404);

        return view('operator-billing', [
            'balance' => HostedCredits::balance(),
            'packSize' => config('hosted.credits_per_pack'),
            'checkoutAvailable' => StripeCreditCheckout::configured(),
            'orders' => DB::table('hosted_credit_orders as orders')
                ->leftJoin('hosted_payment_holds as holds', 'holds.stripe_payment_intent', '=', 'orders.stripe_payment_intent')
                ->where('orders.livemode', (bool) config('hosted.stripe_live'))
                ->whereNotNull('orders.paid_at')->orderByDesc('orders.paid_at')->limit(20)
                ->get(['orders.credits', 'orders.paid_at', 'holds.reason as hold_reason']),
        ]);
    }

    public function checkout(Request $request, StripeCreditCheckout $stripe)
    {
        abort_unless(HostedWorkspace::enabled(), 404);
        abort_unless(StripeCreditCheckout::configured(), 503);

        try {
            $url = $stripe->create($request->user()->email);
        } catch (ConnectionException | RuntimeException $error) {
            report($error);
            return redirect()->route('admin.billing')->withErrors(['checkout' => 'Checkout is temporarily unavailable. Try again shortly.']);
        }

        return redirect()->away($url, 303);
    }

    public function webhook(Request $request, StripeCreditCheckout $stripe)
    {
        abort_unless(HostedWorkspace::enabled(), 404);
        $body = $request->getContent();
        abort_if(strlen($body) > 256 * 1024, 413);
        abort_unless($stripe->signatureValid($body, (string) $request->header('Stripe-Signature')), 400);
        $event = json_decode($body, true, 32);
        abort_unless(is_array($event), 400);
        $stripe->handle($event);

        return response()->noContent();
    }
}
