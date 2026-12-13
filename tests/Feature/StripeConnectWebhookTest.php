<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class StripeConnectWebhookTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'premium.stripe_webhook_secret' => 'whsec_premium',
            'stripe_connect.connected_webhook_secret' => 'whsec_connected',
            'stripe_connect.platform_webhook_secret' => 'whsec_platform',
            'stripe_connect.livemode' => false,
        ]);
        $this->artisan('migrate');
    }

    public function test_direct_charge_event_is_registered_only_once(): void
    {
        $this->freezeSecond();
        $event = $this->connectedEvent();
        $route = 'stripe.connect.webhook';

        $this->sendEvent($route, $event, 'whsec_connected')->assertNoContent();
        $this->travel(1)->minute();
        $this->sendEvent($route, $event, 'whsec_connected')->assertNoContent();
        $this->assertDatabaseCount('stripe_connect_events', 1);
        $this->assertDatabaseHas('stripe_connect_events', [
            'event_id' => 'evt_direct',
            'type' => 'payment_intent.succeeded',
            'account_id' => 'acct_creator',
            'object_id' => 'pi_direct',
            'event_created' => $event['created'],
            'livemode' => false,
            'received_at' => now()->subMinute()->format('Y-m-d H:i:s'),
        ]);
        $this->assertDatabaseCount('support_payments', 0);
    }

    public function test_application_fee_is_received_only_by_the_platform_destination(): void
    {
        $event = [
            ...$this->connectedEvent(),
            'id' => 'evt_fee',
            'account' => null,
            'type' => 'application_fee.created',
            'data' => ['object' => ['id' => 'fee_direct', 'account' => 'acct_creator']],
        ];

        $this->sendEvent('stripe.connect.webhook', $event, 'whsec_connected')->assertNoContent();
        $this->sendEvent('stripe.connect.platform.webhook', $event, 'whsec_connected')->assertBadRequest();
        $this->assertDatabaseCount('stripe_connect_events', 0);

        $this->sendEvent('stripe.connect.platform.webhook', $event, 'whsec_platform')->assertNoContent();
        $this->assertDatabaseHas('stripe_connect_events', [
            'event_id' => 'evt_fee',
            'type' => 'application_fee.created',
            'account_id' => 'acct_creator',
            'object_id' => 'fee_direct',
        ]);
    }

    public function test_connected_destination_rejects_invalid_signatures_and_missing_account(): void
    {
        $route = 'stripe.connect.webhook';
        $event = $this->connectedEvent();

        $this->sendEvent($route, $event, 'whsec_premium')->assertBadRequest();
        $this->sendEvent($route, $event, 'whsec_connected', time() - 301)->assertBadRequest();
        $this->sendEvent($route, [...$event, 'account' => null], 'whsec_connected')->assertBadRequest();
        $this->sendEvent('stripe.webhook', $event, 'whsec_connected')->assertBadRequest();
        $this->assertDatabaseCount('stripe_connect_events', 0);
    }

    public function test_only_the_configured_mode_is_registered(): void
    {
        $route = 'stripe.connect.webhook';
        $event = $this->connectedEvent();
        $liveEvent = [...$event, 'livemode' => true];

        $this->sendEvent($route, $liveEvent, 'whsec_connected')->assertNoContent();
        config(['stripe_connect.livemode' => true]);
        $this->sendEvent($route, $event, 'whsec_connected')->assertNoContent();
        $this->assertDatabaseCount('stripe_connect_events', 0);

        $this->sendEvent($route, $liveEvent, 'whsec_connected')->assertNoContent();
        $this->assertDatabaseHas('stripe_connect_events', ['event_id' => 'evt_direct', 'livemode' => true]);
    }

    public function test_dedicated_live_destinations_accept_only_live_events_and_keep_the_sandbox_separate(): void
    {
        config([
            'stripe_connect.live.secret' => 'sk_live_example',
            'stripe_connect.live.connected_webhook_secret' => 'whsec_live_connected',
            'stripe_connect.live.platform_webhook_secret' => 'whsec_live_platform',
        ]);
        $sandbox = $this->connectedEvent();
        $live = [...$sandbox, 'id' => 'evt_live', 'livemode' => true, 'type' => 'account.updated'];

        $this->sendEvent('stripe.connect.live.webhook', $live, 'whsec_connected')->assertBadRequest();
        $this->sendEvent('stripe.connect.live.webhook', $sandbox, 'whsec_live_connected')->assertNoContent();
        $this->assertDatabaseCount('stripe_connect_events', 0);
        $this->sendEvent('stripe.connect.live.webhook', $live, 'whsec_live_connected')->assertNoContent();
        $this->assertDatabaseHas('stripe_connect_events', ['event_id' => 'evt_live', 'livemode' => true]);

        $fee = [...$live, 'id' => 'evt_livefee', 'account' => null, 'type' => 'application_fee.created',
            'data' => ['object' => ['id' => 'fee_live']]];
        Http::preventStrayRequests();
        Http::fake(['api.stripe.com/v1/application_fees/fee_live' => Http::response(['account' => 'acct_creator', 'charge' => 'ch_direct'])]);
        $this->sendEvent('stripe.connect.live.platform.webhook', $fee, 'whsec_live_connected')->assertBadRequest();
        $this->sendEvent('stripe.connect.live.platform.webhook', $fee, 'whsec_live_platform')->assertNoContent();
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer sk_live_example'));
        $this->assertDatabaseHas('stripe_connect_events', ['event_id' => 'evt_livefee', 'livemode' => true]);
        config(['stripe_connect.livemode' => true]);
        $this->sendEvent('stripe.connect.webhook', $sandbox, 'whsec_connected')->assertNoContent();
        $this->assertDatabaseHas('stripe_connect_events', ['event_id' => 'evt_direct', 'livemode' => false]);
    }

    public function test_unconfigured_destination_does_not_acknowledge_delivery(): void
    {
        config(['stripe_connect.connected_webhook_secret' => null]);

        $this->sendEvent('stripe.connect.webhook', $this->connectedEvent(), 'whsec_connected')->assertServiceUnavailable();
        $this->assertDatabaseCount('stripe_connect_events', 0);
    }

    /**
     * @return array{id: string, object: string, type: string, account: string, livemode: bool, created: int, data: array{object: array{id: string}}}
     */
    private function connectedEvent(): array
    {
        return [
            'id' => 'evt_direct',
            'object' => 'event',
            'type' => 'payment_intent.succeeded',
            'account' => 'acct_creator',
            'livemode' => false,
            'created' => time(),
            'data' => ['object' => ['id' => 'pi_direct']],
        ];
    }

    /** @param array<string, mixed> $event */
    private function sendEvent(string $route, array $event, string $secret, ?int $timestamp = null): TestResponse
    {
        $content = json_encode($event, JSON_THROW_ON_ERROR);
        $timestamp ??= time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$content, $secret);

        return $this->call('POST', route($route), server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
        ], content: $content);
    }
}
