<?php

namespace Tests\Feature;

use App\Models\Comic;
use App\Models\PremiumGift;
use App\Models\SupportPayment;
use App\Models\User;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PremiumGiftTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        $this->artisan('migrate');
        config([
            'services.stripe.enabled' => true,
            'premium.enabled' => true,
            'premium.gifts_enabled' => true,
            'premium.stripe_secret' => 'sk_test_example',
            'premium.stripe_webhook_secret' => 'whsec_example',
            'premium.currency' => 'BRL',
            'premium.amounts.monthly' => '9.90',
            'premium.amounts.yearly' => '99.00',
        ]);
    }

    public function test_paid_gift_can_be_redeemed_once_and_refund_revokes_access(): void
    {
        $buyer = User::factory()->create();
        $recipient = User::factory()->create();
        $gift = $this->buyGift($buyer);
        config(['services.stripe.enabled' => false]);
        $session = $this->giftSession($gift, $buyer);
        Http::fake(['api.stripe.com/v1/checkout/sessions/cs_gift' => Http::response($session)]);

        $this->postJson(route('stripe.webhook'), [
            'id' => 'evt_unsigned', 'type' => 'checkout.session.completed',
            'data' => ['object' => ['id' => 'cs_gift']],
        ])->assertStatus(400);
        $this->assertNull($gift->fresh()->code_hash);
        $this->signedEvent('checkout.session.completed', ['id' => 'cs_gift'])->assertOk();
        $this->signedEvent('checkout.session.completed', ['id' => 'cs_gift'])->assertOk();
        $code = $gift->fresh()->codeForBuyer();
        $this->assertNotNull($code);
        $this->assertSame(32, strlen($code));

        $this->actingAs($buyer)->get(route('premium.index'))->assertSee($code);
        $this->post(route('premium.gifts.redeem'), ['code' => $code])->assertInvalid(['code']);
        $this->actingAs($recipient)->post(route('premium.gifts.redeem'), ['code' => $code])
            ->assertRedirect(route('premium.index'));
        $this->assertTrue($recipient->fresh()->hasPremium());
        $this->assertNull($recipient->fresh()->stripe_subscription_id);
        $this->assertTrue($recipient->fresh()->premium_gift_expires_at->greaterThan(now()->addMonths(11)));
        $comic = Comic::factory()->create(['published_at' => now()->addDays(20)]);
        $this->actingAs($recipient->fresh())->get("/comics/id/{$comic->id}")->assertOk();
        $this->post(route('premium.gifts.redeem'), ['code' => $code])->assertInvalid(['code']);
        $otherCode = str_repeat('B', 32);
        $otherGift = PremiumGift::create([
            'buyer_id' => $buyer->id, 'months' => 1, 'amount_cents' => 990, 'currency' => 'brl',
            'paid_at' => now(), 'code_expires_at' => now()->addYear(),
            'code_hash' => hash('sha256', $otherCode),
        ]);
        $this->post(route('premium.gifts.redeem'), ['code' => $otherCode])->assertInvalid(['code']);
        $this->assertNull($otherGift->fresh()->redeemed_at);

        $this->signedEvent('charge.refunded', ['payment_intent' => 'pi_gift'])->assertOk();
        $this->assertFalse($recipient->fresh()->hasPremium());
        $this->actingAs($recipient->fresh())->get("/comics/id/{$comic->id}")->assertNotFound();
        $this->assertNotNull($gift->fresh()->revoked_at);
        $this->assertNull($gift->fresh()->code_secret);
        $this->post(route('premium.gifts.redeem'), ['code' => $otherCode])
            ->assertRedirect(route('premium.index'));
        $this->assertTrue($recipient->fresh()->hasPremium());
    }

    public function test_subscription_checkout_is_acknowledged_without_recording_a_one_time_payment(): void
    {
        $session = [
            'id' => 'cs_subscription',
            'mode' => 'subscription',
            'payment_status' => 'paid',
            'payment_intent' => null,
            'subscription' => 'sub_premium',
        ];
        Http::preventStrayRequests();
        Http::fake(['api.stripe.com/v1/checkout/sessions/cs_subscription' => Http::response($session)]);

        $this->signedEvent('checkout.session.completed', $session)->assertOk();

        $this->assertDatabaseCount('premium_gifts', 0);
        $this->assertDatabaseCount('support_payments', 0);
    }

    public function test_unpaid_or_mismatched_gifts_never_issue_codes(): void
    {
        $buyer = User::factory()->create();
        $gift = $this->buyGift($buyer);
        $session = $this->giftSession($gift, $buyer);
        $unpaidSession = $session;
        $unpaidSession['payment_status'] = 'unpaid';
        $session['amount_total'] = 100;
        Http::fake(['api.stripe.com/v1/checkout/sessions/cs_gift' => Http::sequence()
            ->push($unpaidSession)->push($session)->push($this->giftSession($gift, $buyer))]);
        $this->signedEvent('checkout.session.completed', ['id' => 'cs_gift'])->assertStatus(400);
        $this->assertNull($gift->fresh()->code_hash);

        $this->signedEvent('checkout.session.completed', ['id' => 'cs_gift'])->assertOk();
        $this->assertNull($gift->fresh()->code_hash);

        Http::fake(['api.stripe.com/v1/payment_intents/pi_gift' => Http::response([
            'id' => 'pi_gift', 'amount' => 9900, 'currency' => 'brl',
            'metadata' => ['purpose' => 'premium_gift', 'gift_id' => (string) $gift->id],
        ])]);
        $this->signedEvent('charge.refunded', ['payment_intent' => 'pi_gift'])->assertOk();
        $this->assertNull($gift->fresh()->paid_at);
        $this->assertNotNull($gift->fresh()->revoked_at);
        $this->signedEvent('checkout.session.completed', ['id' => 'cs_gift'])->assertOk();
        $this->assertNull($gift->fresh()->code_hash);
    }

    public function test_gift_checkout_can_be_disabled_and_codes_expire(): void
    {
        $buyer = User::factory()->create();
        $recipient = User::factory()->create();
        $this->post(route('premium.gifts.checkout'), ['months' => '1'])->assertRedirect(route('login'));
        $this->actingAs($buyer)->post(route('premium.gifts.checkout'), ['months' => '5'])->assertInvalid(['months']);
        config(['premium.gifts_enabled' => false]);
        $this->post(route('premium.gifts.checkout'), ['months' => '1'])->assertNotFound();

        $gift = PremiumGift::create([
            'buyer_id' => $buyer->id, 'months' => 1, 'amount_cents' => 990,
            'currency' => 'brl', 'paid_at' => now()->subYears(2),
            'code_expires_at' => now()->subYear(), 'code_hash' => hash('sha256', str_repeat('A', 32)),
        ]);
        $this->actingAs($recipient)->post(route('premium.gifts.redeem'), ['code' => str_repeat('A', 32)])
            ->assertInvalid(['code']);
        $this->assertNull($gift->fresh()->redeemed_at);
    }

    public function test_admin_sees_only_confirmed_aggregate_support_after_refunds(): void
    {
        $admin = User::factory()->create(['admin_level' => 1, 'name' => 'PessoaPrivada']);
        $supporter = User::factory()->create(['name' => 'DoadorPrivado']);
        $payment = SupportPayment::create([
            'user_id' => $supporter->id, 'amount_cents' => 500,
            'currency' => 'brl', 'stripe_session_id' => 'cs_donation',
        ]);
        config(['premium.operating_cost_amount' => '10.00']);
        $this->actingAs($admin)->get(route('admin.premium.index'))
            ->assertSee('Nenhum pagamento confirmado')->assertDontSee('DoadorPrivado');

        Http::preventStrayRequests();
        Http::fake(['api.stripe.com/v1/checkout/sessions/cs_donation' => Http::response([
            'id' => 'cs_donation', 'mode' => 'payment', 'payment_status' => 'paid',
            'amount_total' => 500, 'currency' => 'brl', 'payment_intent' => 'pi_donation',
            'client_reference_id' => (string) $supporter->id,
            'metadata' => ['purpose' => 'donation', 'support_payment_id' => (string) $payment->id],
        ])]);
        $this->signedEvent('checkout.session.completed', ['id' => 'cs_donation'])->assertOk();
        $this->actingAs($admin)->get(route('admin.premium.index'))
            ->assertSee('BRL 5,00 recebidos')->assertSee('50% coberto')
            ->assertDontSee('DoadorPrivado');
        $this->signedEvent('charge.refunded', ['payment_intent' => 'pi_donation'])->assertOk();
        $this->get(route('admin.premium.index'))->assertSee('Nenhum pagamento confirmado');
        $this->assertNotNull($payment->fresh()->refunded_at);
    }

    private function buyGift(User $buyer): PremiumGift
    {
        Http::preventStrayRequests();
        Http::fake(['api.stripe.com/v1/checkout/sessions' => Http::response([
            'id' => 'cs_gift', 'url' => 'https://checkout.stripe.com/c/pay/gift',
        ])]);
        $this->actingAs($buyer)->post(route('premium.gifts.checkout'), ['months' => '12'])
            ->assertRedirect('https://checkout.stripe.com/c/pay/gift');
        Http::assertSent(fn (ClientRequest $request) => str_contains($request->body(), 'mode=payment')
            && str_contains($request->body(), 'unit_amount%5D=9900')
            && ! str_contains($request->body(), 'recurring'));

        return PremiumGift::query()->sole();
    }

    /**
     * @return array<string, mixed>
     */
    private function giftSession(PremiumGift $gift, User $buyer): array
    {
        return [
            'id' => 'cs_gift', 'mode' => 'payment', 'payment_status' => 'paid',
            'amount_total' => 9900, 'currency' => 'brl', 'payment_intent' => 'pi_gift',
            'client_reference_id' => (string) $buyer->id,
            'metadata' => ['purpose' => 'premium_gift', 'gift_id' => (string) $gift->id],
        ];
    }

    /**
     * @param  array<string, mixed>  $object
     */
    private function signedEvent(string $type, array $object): TestResponse
    {
        $body = json_encode([
            'id' => 'evt_'.str_replace('.', '_', $type),
            'type' => $type, 'data' => ['object' => $object],
        ], JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, 'whsec_example');

        return $this->call('POST', route('stripe.webhook'), [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => 't='.$timestamp.',v1='.$signature,
            'CONTENT_TYPE' => 'application/json',
        ], $body);
    }
}
