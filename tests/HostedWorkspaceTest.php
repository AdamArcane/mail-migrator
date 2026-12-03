<?php

namespace Tests;

use App\Models\Operator;
use App\Support\HostedCredits;
use App\Support\HostedWorkspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class HostedWorkspaceTest extends TestCase
{
    use RefreshDatabase, SignsInOperators;

    public function test_self_hosted_installations_leave_registration_and_billing_disabled(): void
    {
        $this->get('/operator/register')->assertNotFound();
        $this->post('/billing/stripe/webhook')->assertNotFound();
        $this->get('/operator/settings/billing', $this->signInOperator())->assertNotFound();
        $this->assertNull(HostedWorkspace::invite('manager@example.com'));
        $this->assertTrue(HostedCredits::covers('any-migration'));
    }

    public function test_registration_requires_current_code_and_creates_a_signed_in_admin_once(): void
    {
        config(['hosted.enabled' => true]);
        $this->get('/operator/register')->assertNotFound();

        $old = HostedWorkspace::invite('manager@example.com');
        $code = HostedWorkspace::invite('manager@example.com');
        $form = ['email' => 'MANAGER@example.com', 'password' => 'fixture-password-for-hosted',
            'password_confirmation' => 'fixture-password-for-hosted'];

        $this->get('/operator/login')->assertOk()->assertSee('Set up your hosted account');
        $this->get('/operator/register')->assertOk()->assertSee('Registration code');
        $this->post('/operator/register', $form + ['code' => $old])->assertSessionHasErrors('code');
        $this->assertNull(session()->getOldInput('code'));
        $this->assertDatabaseEmpty('operators');

        $this->post('/operator/register', $form + ['code' => $code])->assertRedirect('/operator/overview');
        $operator = Operator::sole();
        $this->assertAuthenticatedAs($operator);
        $this->assertSame('admin', $operator->role);
        $this->assertSame('manager@example.com', $operator->email);
        $this->get('/operator/overview')->assertOk();
        $this->post('/operator/register', $form + ['code' => $code])->assertNotFound();
        $this->assertDatabaseCount('operators', 1);
    }

    public function test_checkout_credits_only_a_paid_matching_session_once_and_holds_early_refunds(): void
    {
        config(['hosted.enabled' => true, 'hosted.stripe_key' => 'rk_test_fixture',
            'hosted.stripe_webhook_secret' => 'whsec_fixture', 'hosted.credit_price' => 'price_fixture',
            'hosted.credits_per_pack' => 5]);
        Http::preventStrayRequests();
        $second = (string) Str::uuid();
        Http::fake([
            'https://api.stripe.com/v1/checkout/sessions' => Http::response([
                'id' => 'cs_test_fixture', 'url' => 'https://checkout.stripe.com/c/pay/fixture',
            ]),
            'https://api.stripe.com/v1/payment_intents/pi_delayed' => Http::response([
                'metadata' => ['mail_migrator_order' => $second],
            ]),
            'https://api.stripe.com/v1/payment_intents/pi_unrelated' => Http::response(['metadata' => []]),
        ]);

        $this->get('/operator/settings/billing', $this->signInOperator('operator'))->assertForbidden();
        $headers = $this->signInOperator('admin');
        $this->get('/operator/settings/billing', $headers)->assertOk()->assertSee('Buy 5 credits');
        $this->post('/operator/settings/billing/checkout', [], $headers)
            ->assertStatus(303)->assertRedirect('https://checkout.stripe.com/c/pay/fixture');

        $order = DB::table('hosted_credit_orders')->sole();
        Http::assertSent(fn (Request $request) => $request['mode'] === 'payment'
            && $request['client_reference_id'] === $order->id
            && $request['line_items'][0]['price'] === 'price_fixture');
        $session = ['id' => 'cs_test_fixture', 'client_reference_id' => $order->id, 'mode' => 'payment',
            'payment_status' => 'paid', 'payment_intent' => 'pi_fixture', 'amount_total' => 2500, 'currency' => 'usd'];

        $this->get('/operator/settings/billing?checkout=returned')->assertOk();
        $this->stripeEvent('checkout.session.completed', $session, secret: 'whsec_wrong')->assertBadRequest();
        $this->stripeEvent('checkout.session.completed', array_replace($session, ['id' => 'cs_test_other']))->assertNoContent();
        $this->stripeEvent('checkout.session.completed', array_replace($session, ['payment_status' => 'unpaid']))->assertNoContent();
        $this->assertSame(0, HostedCredits::balance());

        $this->stripeEvent('checkout.session.async_payment_succeeded', $session)->assertNoContent();
        $this->stripeEvent('checkout.session.completed', $session)->assertNoContent();
        $this->assertSame(5, HostedCredits::balance());

        config(['hosted.stripe_live' => true]);
        $this->assertSame(0, HostedCredits::balance());
        config(['hosted.stripe_live' => false]);

        DB::table('hosted_credit_orders')->insert([
            'id' => $second, 'credits' => 5, 'livemode' => false,
            'stripe_session_id' => 'cs_test_delayed', 'created_at' => now(),
        ]);
        $this->stripeEvent('charge.refunded', ['payment_intent' => 'pi_unrelated'])->assertNoContent();
        $this->assertDatabaseEmpty('hosted_payment_holds');
        $this->stripeEvent('charge.refunded', ['payment_intent' => 'pi_delayed'])->assertNoContent();
        $this->stripeEvent('checkout.session.completed', array_replace($session, [
            'id' => 'cs_test_delayed', 'client_reference_id' => $second, 'payment_intent' => 'pi_delayed',
        ]))->assertNoContent();
        $this->assertSame(5, HostedCredits::balance());
        $this->get('/operator/settings/billing')->assertOk()->assertSee('On hold');
    }

    private function stripeEvent(string $type, array $object, string $secret = 'whsec_fixture')
    {
        $body = json_encode(['type' => $type, 'livemode' => false, 'data' => ['object' => $object]], JSON_THROW_ON_ERROR);
        $timestamp = now()->timestamp;
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, $secret);

        return $this->call('POST', '/billing/stripe/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => 't='.$timestamp.',v1='.$signature,
        ], $body);
    }
}
