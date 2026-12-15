<?php

namespace Tests\Feature;

use App\Models\Collection;
use App\Models\Comic;
use App\Models\PremiumGift;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PremiumPixTest extends TestCase
{
    private const API = 'https://api-sandbox.pushinpay.com.br/api';

    private const ID = '9c29870c-9f69-4bb6-90d3-2dce9453bb45';

    private const SECRET = 'test-pushinpay-secret-long-enough';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'app.url' => 'https://comics.example',
            'premium.enabled' => true,
            'premium.currency' => 'BRL',
            'premium.amounts.monthly' => '9.90',
            'services.stripe.enabled' => false,
            'services.pushinpay.enabled' => true,
            'services.pushinpay.token' => 'test-token',
            'services.pushinpay.webhook_secret' => self::SECRET,
        ]);
        $this->artisan('migrate');
        Http::preventStrayRequests();
    }

    public function test_checkout_requires_login_and_pix_configuration(): void
    {
        $this->post(route('premium.pix.store'))->assertRedirect(route('login'));
        config(['services.pushinpay.enabled' => false]);

        $this->actingAs(User::factory()->create())->get(route('premium.index'))->assertDontSeeText('Pagar com Pix');
        $this->post(route('premium.pix.store'))->assertNotFound();

        $this->assertDatabaseCount('premium_pix_payments', 0);
        Http::assertNothingSent();
    }

    public function test_pix_uses_the_server_price_and_reuses_a_pending_charge_only_for_its_owner(): void
    {
        $user = User::factory()->create();
        $this->fakeProvider(self::transaction('created'));

        $this->actingAs($user)->get(route('premium.index'))
            ->assertSeeText('30 dias de Premium via Pix')->assertSeeText('R$ 9,90');
        $receipt = $this->startPayment();
        $this->post(route('premium.pix.store'))->assertRedirect($receipt);
        $this->get($receipt)->assertSeeText('Pix copia e cola')->assertSeeText('00020101234567');
        $this->actingAs(User::factory()->create())->get($receipt)->assertNotFound();
        $this->post(route('premium.pix.refresh', self::ID))->assertNotFound();

        $this->assertDatabaseHas('premium_pix_payments', ['user_id' => $user->id, 'status' => 'pending', 'amount_cents' => 990]);
        $this->assertDatabaseCount('premium_pix_payments', 1);
        $this->assertFalse($user->fresh()->hasPremium());
        $requests = Http::recorded(fn (Request $request): bool => $request->method() === 'POST');
        $this->assertCount(1, $requests);
        $this->assertSame(['value' => 990, 'webhook_url' => 'https://comics.example/pushinpay/webhook'], $requests[0][0]->data());
        $this->assertTrue($requests[0][0]->hasHeader('Authorization', 'Bearer test-token'));
    }

    public function test_webhook_rejects_forgery_and_activates_premium_for_thirty_days_only_once(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 15)->startOfDay());
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->fakeProvider(Http::sequence()->push(self::transaction('created'))->push(self::transaction('paid'))
            ->whenEmpty(Http::response(self::transaction('paid'))));
        $receipt = $this->startPayment();
        $webhook = route('pushinpay.webhook');
        $payload = ['id' => strtoupper(self::ID), 'status' => 'paid', 'value' => 990];

        $this->postJson($webhook, $payload)->assertForbidden();
        $this->postJson($webhook, $payload, ['X-PushinPay-Secret' => self::SECRET])->assertServiceUnavailable();
        $this->assertFalse($user->fresh()->hasPremium());
        $this->postJson($webhook, $payload, ['X-PushinPay-Secret' => self::SECRET])
            ->assertServiceUnavailable()->assertHeader('Retry-After', '60');
        Http::assertSentCount(2);
        $this->travel(61)->seconds();

        config(['services.pushinpay.enabled' => false]);
        $this->postJson($webhook, $payload, ['X-PushinPay-Secret' => self::SECRET])->assertNoContent();
        $this->get($receipt)->assertSeeText('Pagamento confirmado')->assertDontSeeText('Pix copia e cola');
        $this->get(route('premium.index'))->assertSeeText('Meus pagamentos por Pix')->assertSee($receipt);
        $this->assertDatabaseHas('premium_pix_payments', ['id' => self::ID, 'status' => 'paid']);
        $this->assertSame('2027-01-14', $user->fresh()->premium_pix_expires_at->toDateString());
        $this->assertTrue($user->fresh()->hasPremium());

        $this->travel(29)->days();
        $this->postJson($webhook, $payload, ['X-PushinPay-Secret' => self::SECRET])->assertNoContent();
        $this->assertSame('2027-01-14', $user->fresh()->premium_pix_expires_at->toDateString());
        $this->travel(1)->day();
        $this->assertFalse($user->fresh()->hasPremium());
    }

    public function test_manual_reconciliation_rejects_inconsistent_amount_and_preserves_other_benefits_after_refund(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->fakeProvider(Http::sequence()->push(self::transaction('paid', '991'))
            ->push(self::transaction('paid'))->push(self::transaction('refunded')));
        $receipt = $this->startPayment();
        $refresh = route('premium.pix.refresh', self::ID);

        $this->post($refresh)->assertStatus(502);
        $this->assertFalse($user->fresh()->hasPremium());
        $this->travel(61)->seconds();
        $this->post($refresh)->assertRedirect($receipt);
        $this->assertTrue($user->fresh()->hasPremium());
        $user->forceFill(['premium_gift_expires_at' => now()->addDays(10)])->save();
        $this->travel(61)->seconds();
        $this->post($refresh)->assertRedirect($receipt);

        $this->get($receipt)->assertSeeText('Este pagamento foi estornado.');
        $this->assertDatabaseHas('premium_pix_payments', ['id' => self::ID, 'status' => 'refunded']);
        $this->assertNull($user->fresh()->premium_pix_expires_at);
        $this->assertTrue($user->fresh()->hasPremium());
    }

    public function test_expired_pix_can_be_replaced_but_a_failed_gateway_does_not_create_a_payment(): void
    {
        $this->actingAs(User::factory()->create());
        Http::fake([
            self::API.'/pix/cashIn' => Http::sequence()->push(self::charge())->pushStatus(503)
                ->push(self::charge('8c29870c-9f69-4bb6-90d3-2dce9453bb45')),
            self::API.'/transactions/'.self::ID => Http::response(self::transaction('expired')),
        ]);
        $this->startPayment();
        $this->travel(2)->minutes();

        $this->post(route('premium.pix.store'))->assertStatus(502);
        $this->assertDatabaseCount('premium_pix_payments', 1);
        $this->travel(61)->seconds();
        $this->post(route('premium.pix.store'))->assertRedirect(route('premium.pix.show', '8c29870c-9f69-4bb6-90d3-2dce9453bb45'));

        $this->assertDatabaseHas('premium_pix_payments', ['id' => self::ID, 'status' => 'expired']);
        $this->assertDatabaseCount('premium_pix_payments', 2);
    }

    public function test_collection_cards_honor_an_active_pix_pass(): void
    {
        $owner = User::factory()->create(['premium_pix_expires_at' => now()->addDay()]);
        $first = Comic::factory()->create();
        $selected = Comic::factory()->create();
        $collection = Collection::create([
            'name' => 'Capas', 'user_id' => $owner->id, 'premium_cover_comic_id' => $selected->id,
        ]);
        $collection->comics()->attach([$first->id => ['order' => 0], $selected->id => ['order' => 1]]);

        Collection::attachCovers([$collection]);

        $this->assertSame($selected->id, $collection->coverComic()->id);
    }

    public function test_pix_donation_is_recorded_without_granting_premium_and_canceled_payment_is_reversed(): void
    {
        config(['premium.enabled' => false, 'premium.donations_enabled' => true, 'premium.donation_amounts.small' => '9.90']);
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->fakeProvider(Http::sequence()->push(self::transaction('paid'))->push(self::transaction('canceled')));

        $this->get(route('premium.index'))->assertSee('value="donation:small"', false);
        $this->post(route('premium.pix.store'), ['offer' => 'premium:monthly'])->assertNotFound();
        $receipt = $this->startPayment('donation:small');
        $this->post(route('premium.pix.refresh', self::ID))->assertRedirect($receipt);
        $this->assertDatabaseHas('support_payments', [
            'pushinpay_payment_id' => self::ID, 'kind' => 'donation', 'amount_cents' => 990, 'refunded_at' => null,
        ]);
        $this->assertFalse($user->fresh()->hasPremium());

        $this->travel(61)->seconds();
        $this->post(route('premium.pix.refresh', self::ID))->assertRedirect($receipt);
        $this->get($receipt)->assertSeeText('Este pagamento foi estornado.');
        $this->assertDatabaseMissing('support_payments', ['pushinpay_payment_id' => self::ID, 'refunded_at' => null]);
    }

    public function test_pix_gift_reuses_existing_redemption_and_revokes_only_the_gift_after_a_refund(): void
    {
        config(['premium.gifts_enabled' => true]);
        $buyer = User::factory()->create();
        $recipient = User::factory()->create();
        $this->actingAs($buyer);
        $this->fakeProvider(Http::sequence()->push(self::transaction('paid'))->push(self::transaction('canceled')));

        $this->get(route('premium.index'))->assertSee('value="gift:1"', false);
        $receipt = $this->startPayment('gift:1');
        $this->assertDatabaseCount('premium_gifts', 0);
        $this->post(route('premium.pix.refresh', self::ID))->assertRedirect($receipt);

        $gift = PremiumGift::query()->where('pushinpay_payment_id', self::ID)->firstOrFail();
        $this->assertFalse($buyer->fresh()->hasPremium());
        $this->actingAs($recipient)->post(route('premium.gifts.redeem'), ['code' => $gift->codeForBuyer()])
            ->assertRedirect(route('premium.index'));
        $this->assertTrue($recipient->fresh()->hasPremium());

        $this->travel(61)->seconds();
        $this->actingAs($buyer)->post(route('premium.pix.refresh', self::ID))->assertRedirect($receipt);
        $this->assertFalse($recipient->fresh()->hasPremium());
        $this->assertNull($gift->fresh()->codeForBuyer());
        $this->assertDatabaseCount('premium_gifts', 1);
    }

    public function test_configured_yearly_pix_pass_grants_365_days(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 15)->startOfDay());
        config(['premium.amounts.yearly' => '9.90']);
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->fakeProvider(self::transaction('paid'));

        $this->get(route('premium.index'))->assertSeeText('365 dias de Premium via Pix');
        $receipt = $this->startPayment('premium:yearly');
        $this->post(route('premium.pix.refresh', self::ID))->assertRedirect($receipt);

        $this->assertSame('2027-12-15', $user->fresh()->premium_pix_expires_at->toDateString());
        $this->assertDatabaseHas('support_payments', ['pushinpay_payment_id' => self::ID, 'kind' => 'premium_pix']);
    }

    private function startPayment(string $offer = 'premium:monthly'): string
    {
        $receipt = route('premium.pix.show', self::ID);
        $this->post(route('premium.pix.store'), ['offer' => $offer, 'value' => 1])->assertRedirect($receipt);

        return $receipt;
    }

    private function fakeProvider(array|ResponseSequence $transaction): void
    {
        Http::fake([
            self::API.'/pix/cashIn' => Http::response(self::charge()),
            self::API.'/transactions/'.self::ID => is_array($transaction) ? Http::response($transaction) : $transaction,
        ]);
    }

    private static function charge(string $id = self::ID): array
    {
        return ['id' => $id, 'value' => 990, 'status' => 'created',
            'qr_code' => '00020101234567', 'qr_code_base64' => 'data:image/png;base64,iVBORw0KGgo='];
    }

    private static function transaction(string $status, string $amount = '990'): array
    {
        return ['id' => strtoupper(self::ID), 'value' => $amount, 'status' => $status, 'payment_type' => 'pix'];
    }
}
