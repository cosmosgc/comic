<?php

namespace Tests\Feature;

use App\Models\PremiumSetting;
use App\Models\SupportPayment;
use App\Models\User;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class StripeInvoiceReconciliationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        $this->artisan('migrate');
        config([
            'premium.stripe_secret' => 'sk_test_example',
            'premium.stripe_webhook_secret' => 'whsec_example',
            'premium.currency' => 'BRL',
        ]);
    }

    public function test_signed_paid_invoice_is_counted_once_and_refunds_remove_it(): void
    {
        $subscriber = User::factory()->create([
            'stripe_customer_id' => 'cus_invoice', 'stripe_subscription_id' => 'sub_invoice',
            'premium_status' => 'active',
        ]);
        $admin = User::factory()->create(['admin_level' => 1]);
        $this->fakeInvoice($this->invoice($subscriber));

        $this->postJson(route('stripe.webhook'), [
            'id' => 'evt_unsigned', 'type' => 'invoice.paid',
            'data' => ['object' => ['id' => 'in_invoice']],
        ])->assertStatus(400);
        $this->assertDatabaseCount('support_payments', 0);

        $this->signedEvent('invoice.paid', ['id' => 'in_invoice'])->assertOk();
        $this->assertDatabaseHas('support_payments', ['stripe_invoice_id' => 'in_invoice', 'livemode' => true]);
        SupportPayment::query()->update(['livemode' => null]);
        $this->signedEvent('invoice.paid', ['id' => 'in_invoice'])->assertOk();
        $this->assertDatabaseHas('support_payments', ['stripe_invoice_id' => 'in_invoice', 'livemode' => true]);
        $this->assertDatabaseCount('support_payments', 1);
        $this->actingAs($admin)->get(route('admin.premium.index'))
            ->assertSee('BRL 9,90 recebidos')->assertSee('Neste mês (BRL): 9,90');

        $this->signedEvent('charge.refunded', ['payment_intent' => 'pi_invoice'])->assertOk();
        $this->get(route('admin.premium.index'))->assertSee('Nenhum pagamento confirmado');
        $this->assertNotNull(SupportPayment::query()->sole()->refunded_at);
        $this->signedEvent('invoice.paid', ['id' => 'in_invoice'])->assertOk();
        $this->assertDatabaseCount('support_payments', 1);
        $this->assertNotNull(SupportPayment::query()->sole()->refunded_at);
    }

    public function test_invoice_arriving_before_the_subscription_link_is_retried_then_recorded(): void
    {
        $subscriber = User::factory()->create();
        $invoice = $this->invoice($subscriber);
        $invoice['customer'] = 'cus_invoice';
        $invoice['parent']['subscription_details']['subscription'] = 'sub_invoice';
        $invoice['parent']['subscription_details']['metadata']['premium_plan'] = 'monthly';
        $this->fakeInvoice($invoice);

        $this->signedEvent('invoice.paid', ['id' => 'in_invoice'])->assertServiceUnavailable();
        $this->assertDatabaseCount('support_payments', 0);
        Http::assertSentCount(1);

        $subscriber->forceFill(['stripe_customer_id' => 'cus_invoice', 'stripe_subscription_id' => 'sub_invoice'])->save();
        $this->signedEvent('invoice.paid', ['id' => 'in_invoice'])->assertOk();
        $this->assertDatabaseHas('support_payments', ['user_id' => $subscriber->id, 'stripe_invoice_id' => 'in_invoice', 'amount_cents' => 990]);
        Http::assertSent(fn (ClientRequest $request) => str_contains($request->url(), '/v1/invoice_payments')
            && $request->hasHeader('Stripe-Version', '2025-03-31.basil'));
    }

    public function test_historical_refund_before_invoice_reconciliation_is_excluded(): void
    {
        $subscriber = User::factory()->create([
            'stripe_customer_id' => 'cus_invoice', 'stripe_subscription_id' => 'sub_invoice',
        ]);
        $this->fakeInvoice($this->invoice($subscriber, 'in_invoice', now()->subMonths(2)->timestamp));
        $this->signedEvent('charge.dispute.created', ['payment_intent' => 'pi_invoice'])->assertOk();
        $this->signedEvent('invoice.paid', ['id' => 'in_invoice'])->assertOk();
        $this->assertNotNull(SupportPayment::query()->sole()->refunded_at);
        $this->assertDatabaseCount('support_refunds', 1);
    }

    public function test_backfill_checks_stripe_for_refunds_that_happened_before_webhooks_were_registered(): void
    {
        $subscriber = User::factory()->create([
            'stripe_customer_id' => 'cus_invoice', 'stripe_subscription_id' => 'sub_invoice',
        ]);
        $intent = $this->intent();
        $intent['latest_charge']['amount_refunded'] = 100;
        $this->fakeInvoice($this->invoice($subscriber), $intent);

        $this->signedEvent('invoice.paid', ['id' => 'in_invoice'])->assertOk();
        $this->assertNotNull(SupportPayment::query()->sole()->refunded_at);
        $this->assertDatabaseHas('support_refunds', ['stripe_payment_intent_id' => 'pi_invoice']);
        $admin = User::factory()->create(['admin_level' => 1]);
        $this->actingAs($admin)->get(route('admin.premium.index'))
            ->assertSee('Nenhum pagamento confirmado');
    }

    public function test_backfill_advances_in_batches_without_counting_unrelated_invoices_or_old_revenue_this_month(): void
    {
        $subscriber = User::factory()->create([
            'stripe_customer_id' => 'cus_invoice', 'stripe_subscription_id' => 'sub_invoice',
        ]);
        $admin = User::factory()->create(['admin_level' => 1]);
        $old = $this->invoice($subscriber, 'in_old', now()->subMonths(2)->timestamp);
        $unrelated = $this->invoice($subscriber, 'in_unknown');
        $unrelated['id'] = 'in_unknown';
        $unrelated['customer'] = 'cus_foreign';

        Http::preventStrayRequests();
        Http::fake([
            'api.stripe.com/v1/invoices?*' => Http::sequence()
                ->push(['data' => [$unrelated], 'has_more' => true])
                ->push(['data' => [$old], 'has_more' => false]),
            'api.stripe.com/v1/invoice_payments*' => Http::response([
                'data' => [$this->invoicePayment('in_old', now()->subMonths(2)->timestamp)],
                'has_more' => false,
            ]),
            'api.stripe.com/v1/payment_intents/pi_invoice*' => Http::response($this->intent()),
        ]);

        $this->actingAs($subscriber)->post(route('admin.premium.reconcile'))->assertRedirect('/');
        $this->assertDatabaseCount('support_payments', 0);
        $this->actingAs($admin)->post(route('admin.premium.reconcile'))
            ->assertRedirect(route('admin.premium.index'));
        $this->assertSame('in_unknown', PremiumSetting::query()->find('invoice_reconciliation_cursor')->value);
        $this->post(route('admin.premium.reconcile'))->assertRedirect(route('admin.premium.index'));
        $this->assertSame('done', PremiumSetting::query()->find('invoice_reconciliation_cursor')->value);
        $this->assertDatabaseCount('support_payments', 1);
        $this->get(route('admin.premium.index'))
            ->assertSee('BRL 9,90 recebidos')->assertSee('Neste mês (BRL): 0,00');
        Http::assertSent(fn (ClientRequest $request) => str_contains($request->url(), 'starting_after=in_unknown'));
    }

    public function test_unverified_payment_intent_never_enters_totals(): void
    {
        $subscriber = User::factory()->create([
            'stripe_customer_id' => 'cus_invoice', 'stripe_subscription_id' => 'sub_invoice',
        ]);
        $intent = $this->intent();
        $intent['status'] = 'processing';
        $this->fakeInvoice($this->invoice($subscriber), $intent);
        $this->signedEvent('invoice.paid', ['id' => 'in_invoice'])->assertStatus(500);
        $this->assertDatabaseCount('support_payments', 0);
    }

    public function test_unrelated_refund_without_payment_intent_does_not_trigger_retries(): void
    {
        $this->signedEvent('charge.refunded', ['payment_intent' => null])->assertOk();
        $this->assertDatabaseCount('support_refunds', 0);
    }

    /**
     * @return array<string, mixed>
     */
    private function invoice(User $subscriber, string $id = 'in_invoice', ?int $paidAt = null): array
    {
        return [
            'id' => $id, 'status' => 'paid', 'amount_paid' => 990, 'currency' => 'brl', 'livemode' => true,
            'customer' => $subscriber->stripe_customer_id, 'created' => $paidAt ?? time(),
            'status_transitions' => ['paid_at' => $paidAt ?? time()],
            'parent' => ['subscription_details' => [
                'subscription' => $subscriber->stripe_subscription_id,
                'metadata' => ['user_id' => (string) $subscriber->id],
            ]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function invoicePayment(string $invoice = 'in_invoice', ?int $paidAt = null): array
    {
        return [
            'id' => 'inpay_invoice', 'invoice' => $invoice, 'status' => 'paid', 'amount_paid' => 990,
            'currency' => 'brl', 'payment' => ['type' => 'payment_intent', 'payment_intent' => 'pi_invoice'],
            'status_transitions' => ['paid_at' => $paidAt ?? time()],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function intent(): array
    {
        return [
            'id' => 'pi_invoice', 'status' => 'succeeded', 'currency' => 'brl',
            'customer' => 'cus_invoice', 'amount_received' => 990,
            'latest_charge' => [
                'payment_intent' => 'pi_invoice', 'refunded' => false,
                'disputed' => false, 'amount_refunded' => 0,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $invoice
     * @param  array<string, mixed>|null  $intent
     */
    private function fakeInvoice(array $invoice, ?array $intent = null): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'api.stripe.com/v1/invoices/'.$invoice['id'] => Http::response($invoice),
            'api.stripe.com/v1/invoice_payments*' => Http::response([
                'data' => [$this->invoicePayment($invoice['id'])], 'has_more' => false,
            ]),
            'api.stripe.com/v1/payment_intents/pi_invoice*' => Http::response($intent ?? $this->intent()),
        ]);
    }

    /**
     * @param  array<string, mixed>  $object
     */
    private function signedEvent(string $type, array $object): TestResponse
    {
        $body = json_encode(['id' => 'evt_invoice', 'type' => $type, 'data' => ['object' => $object]], JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, 'whsec_example');

        return $this->call('POST', route('stripe.webhook'), [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => 't='.$timestamp.',v1='.$signature,
            'CONTENT_TYPE' => 'application/json',
        ], $body);
    }
}
