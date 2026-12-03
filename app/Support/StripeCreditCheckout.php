<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

final class StripeCreditCheckout
{
    public static function configured(): bool
    {
        $mode = config('hosted.stripe_live') ? 'live' : 'test';

        return HostedWorkspace::enabled()
            && preg_match('/\A(?:rk|sk)_'.$mode.'_\w+\z/', (string) config('hosted.stripe_key'))
            && str_starts_with((string) config('hosted.stripe_webhook_secret'), 'whsec_')
            && preg_match('/\Aprice_\w+\z/', (string) config('hosted.credit_price'))
            && config('hosted.credits_per_pack') > 0;
    }

    public function create(string $email): string
    {
        $id = (string) Str::uuid();
        DB::table('hosted_credit_orders')->insert([
            'id' => $id, 'livemode' => (bool) config('hosted.stripe_live'),
            'credits' => config('hosted.credits_per_pack'), 'created_at' => now(),
        ]);

        $session = $this->request('POST', 'checkout/sessions', [
            'mode' => 'payment',
            'line_items' => [['price' => config('hosted.credit_price'), 'quantity' => 1]],
            'customer_email' => $email,
            'client_reference_id' => $id,
            'payment_intent_data' => ['metadata' => ['mail_migrator_order' => $id]],
            'success_url' => route('admin.billing', ['checkout' => 'returned']),
            'cancel_url' => route('admin.billing'),
            'integration_identifier' => 'mail-migrator-credits-kqvpmzrt',
        ], ['Idempotency-Key' => $id]);

        $url = $session['url'] ?? null;
        $sessionId = $session['id'] ?? null;
        if (! is_string($url) || ! str_starts_with($url, 'https://checkout.stripe.com/')
            || ! is_string($sessionId) || ! preg_match('/\Acs_(?:test|live)_\w+\z/', $sessionId)) {
            throw new RuntimeException('Stripe returned an invalid Checkout Session.');
        }
        DB::table('hosted_credit_orders')->where('id', $id)->update(['stripe_session_id' => $sessionId]);

        return $url;
    }

    public function signatureValid(string $body, string $header): bool
    {
        $secret = (string) config('hosted.stripe_webhook_secret');
        if (! HostedWorkspace::enabled() || ! str_starts_with($secret, 'whsec_')) {
            return false;
        }

        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $pair) {
            [$name, $value] = array_pad(explode('=', trim($pair), 2), 2, '');
            if ($name === 't') {
                $timestamp = $value;
            } elseif ($name === 'v1') {
                $signatures[] = $value;
            }
        }

        if ($timestamp === null || ! ctype_digit($timestamp) || abs(now()->timestamp - (int) $timestamp) > 300) {
            return false;
        }
        $expected = hash_hmac('sha256', $timestamp.'.'.$body, $secret);

        return array_any($signatures, fn (string $signature) => hash_equals($expected, $signature));
    }

    public function handle(array $event): void
    {
        $object = $event['data']['object'] ?? null;
        if (($event['livemode'] ?? null) !== (bool) config('hosted.stripe_live') || ! is_array($object)) {
            return;
        }
        $type = $event['type'] ?? '';
        if (in_array($type, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)) {
            $this->fulfill($object);
            return;
        }
        if (in_array($type, ['charge.refunded', 'charge.dispute.created', 'radar.early_fraud_warning.created'], true)) {
            $this->hold($type, $object);
        }
    }

    private function fulfill(array $session): void
    {
        $intent = $session['payment_intent'] ?? null;
        $amount = $session['amount_total'] ?? null;
        $currency = $session['currency'] ?? null;
        $id = $session['client_reference_id'] ?? null;
        $sessionId = $session['id'] ?? null;
        if (($session['payment_status'] ?? null) !== 'paid' || ($session['mode'] ?? null) !== 'payment'
            || ! is_string($intent) || ! preg_match('/\Api_\w+\z/', $intent) || ! is_int($amount) || $amount < 1
            || ! is_string($currency) || ! preg_match('/\A[a-z]{3}\z/', $currency)
            || ! is_string($id) || ! Str::isUuid($id) || ! is_string($sessionId)) {
            return;
        }

        DB::table('hosted_credit_orders')->where('id', $id)->where('stripe_session_id', $sessionId)
            ->where('livemode', (bool) config('hosted.stripe_live'))
            ->whereNull('paid_at')->update([
                'stripe_payment_intent' => $intent, 'paid_at' => now(), 'amount' => $amount, 'currency' => $currency,
            ]);
    }

    private function hold(string $type, array $payment): void
    {
        $intent = $payment['payment_intent'] ?? null;
        $charge = $payment['charge'] ?? null;
        if ($intent === null && is_string($charge) && preg_match('/\Ach_\w+\z/', $charge)) {
            $intent = $this->request('GET', 'charges/'.$charge)['payment_intent'] ?? null;
        }
        if (! is_string($intent) || ! preg_match('/\Api_\w+\z/', $intent)) {
            return;
        }
        $orders = DB::table('hosted_credit_orders')->where('livemode', (bool) config('hosted.stripe_live'));
        if (! (clone $orders)->where('stripe_payment_intent', $intent)->exists()) {
            // A hold can precede Checkout fulfillment, when the order has no PaymentIntent ID yet.
            $id = $this->request('GET', 'payment_intents/'.$intent)['metadata']['mail_migrator_order'] ?? null;
            if (! is_string($id) || ! Str::isUuid($id) || ! $orders->where('id', $id)->whereNotNull('stripe_session_id')->exists()) {
                return;
            }
        }

        DB::table('hosted_payment_holds')->insertOrIgnore([
            'stripe_payment_intent' => $intent, 'reason' => $type, 'created_at' => now(),
        ]);
    }

    private function request(string $method, string $path, array $fields = [], array $headers = []): array
    {
        $response = Http::asForm()->acceptJson()->withToken((string) config('hosted.stripe_key'))
            ->withHeaders($headers + ['Stripe-Version' => '2026-11-18.endive'])
            ->withoutRedirecting()->connectTimeout(5)->timeout(15)
            ->send($method, 'https://api.stripe.com/v1/'.$path, $fields === [] ? [] : ['form_params' => $fields]);
        $data = $response->json();
        if (! $response->successful() || ! is_array($data)) {
            throw new RuntimeException('Stripe API request failed with HTTP '.$response->status().'.');
        }

        return $data;
    }
}
