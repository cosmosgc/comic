<?php

namespace Tests\Feature;

use App\Models\Collection;
use App\Models\Comic;
use App\Models\Post;
use App\Models\User;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PremiumTest extends TestCase
{
    private array $stripeSubscription = [];

    private bool $stripeWebhookFaked = false;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite']);
        config(['database.connections.sqlite.database' => ':memory:']);
        $this->artisan('migrate');
        config([
            'services.stripe.enabled' => true,
            'premium.enabled' => true,
            'premium.stripe_secret' => 'sk_test_example',
            'premium.stripe_webhook_secret' => 'whsec_example',
            'premium.currency' => 'BRL',
            'premium.amounts.monthly' => '9.90',
            'premium.amounts.yearly' => '99.00',
            'premium.donations_enabled' => false,
            'premium.donation_amounts.small' => '5.00',
            'premium.donation_amounts.medium' => '10.00',
            'premium.donation_amounts.large' => '25.00',
            'premium.legacy_prices.monthly' => null,
            'premium.legacy_prices.yearly' => null,
        ]);
    }

    public function test_checkout_is_optional_and_only_authenticated_users_can_start_it(): void
    {
        $this->post(route('premium.checkout'), ['plan' => 'monthly'])->assertRedirect(route('login'));

        $user = User::factory()->create();
        Http::preventStrayRequests();
        Http::fake(['api.stripe.com/v1/checkout/sessions' => Http::response([
            'id' => 'cs_premium',
            'url' => 'https://checkout.stripe.com/c/pay/test',
        ])]);

        $this->actingAs($user)->post(route('premium.checkout'), ['plan' => 'monthly'])
            ->assertRedirect('https://checkout.stripe.com/c/pay/test');
        Http::assertSent(fn (ClientRequest $request) => $request->hasHeader('Authorization')
            && str_contains($request->body(), 'unit_amount%5D=990')
            && str_contains($request->body(), 'currency%5D=brl')
            && str_contains($request->body(), 'premium_plan'));

        $this->post(route('premium.checkout'), ['plan' => 'other'])->assertInvalid(['plan']);
        config(['premium.enabled' => false]);
        $this->post(route('premium.checkout'), ['plan' => 'monthly'])->assertNotFound();
    }

    public function test_only_signed_subscription_events_for_the_selected_amount_grant_access(): void
    {
        $user = User::factory()->create();
        $event = $this->event($user);

        $this->postJson(route('stripe.webhook'), $event)->assertStatus(400);
        $this->signedEvent($event)->assertOk();
        $this->assertTrue($user->fresh()->hasPremium());
        $this->assertSame('cus_test', $user->fresh()->stripe_customer_id);

        $this->actingAs($user->fresh())->post(route('premium.checkout'), ['plan' => 'monthly'])->assertForbidden();
        $this->post(route('profile.update'), [
            'name' => $user->name, 'email' => $user->email, 'profile_theme' => 'aurora',
        ])->assertRedirect(route('profile.show'));
        $this->assertSame('aurora', $user->fresh()->profileTheme());
        $this->get(route('profile.show'))->assertSee('from-teal-800');

        $event['id'] = 'evt_cancel';
        $event['created']++;
        $event['data']['object']['status'] = 'canceled';
        $this->signedEvent($event)->assertOk();
        $this->assertFalse($user->fresh()->hasPremium());
        $this->assertSame('classic', $user->fresh()->profileTheme());
        $this->actingAs($user->fresh());
        $this->post(route('profile.update'), [
            'name' => $user->name, 'email' => $user->email, 'profile_theme' => 'aurora',
        ])->assertForbidden();

        $event['created'] -= 1;
        $event['data']['object']['status'] = 'active';
        $this->signedEvent($event)->assertOk();
        $this->assertFalse($user->fresh()->hasPremium());
    }

    public function test_disabled_stripe_blocks_new_premium_checkouts_and_donations(): void
    {
        config([
            'services.stripe.enabled' => false,
            'premium.donations_enabled' => true,
            'premium.gifts_enabled' => true,
        ]);
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create());

        $this->post(route('premium.checkout'), ['plan' => 'monthly'])->assertNotFound();
        $this->post(route('premium.donate'), ['option' => 'small'])->assertNotFound();
        $this->post(route('premium.gifts.checkout'), ['months' => 1])->assertNotFound();

        $this->assertDatabaseCount('support_payments', 0);
        $this->assertDatabaseCount('premium_gifts', 0);
        Http::assertNothingSent();
    }

    public function test_premium_early_access_is_revoked_when_stripe_cancels_the_subscription(): void
    {
        $user = User::factory()->create();
        $comic = Comic::factory()->create(['published_at' => now()->addDays(20)]);
        $event = $this->event($user);

        $this->signedEvent($event)->assertOk();
        $this->actingAs($user->fresh())->get("/comics/id/{$comic->id}")->assertOk();

        $event['id'] = 'evt_ended';
        $event['created']++;
        $event['data']['object']['status'] = 'canceled';
        $this->signedEvent($event)->assertOk();
        $this->actingAs($user->fresh())->get("/comics/id/{$comic->id}")->assertNotFound();
    }

    public function test_annual_checkout_charges_the_shown_currency_and_amount(): void
    {
        config(['premium.currency' => 'USD', 'premium.amounts.yearly' => '12.50']);
        $user = User::factory()->create();
        Http::preventStrayRequests();
        Http::fake(['api.stripe.com/v1/checkout/sessions' => Http::response([
            'id' => 'cs_annual',
            'url' => 'https://checkout.stripe.com/c/pay/annual',
        ])]);

        $this->actingAs($user)->get(route('premium.index'))->assertOk()->assertSee('US$ 12,50');
        $this->post(route('premium.checkout'), ['plan' => 'yearly'])
            ->assertRedirect('https://checkout.stripe.com/c/pay/annual');
        Http::assertSent(fn (ClientRequest $request) => str_contains($request->body(), 'unit_amount%5D=1250')
            && str_contains($request->body(), 'currency%5D=usd')
            && str_contains($request->body(), 'interval%5D=year'));
    }

    public function test_subscription_checkout_reuses_an_open_session_and_blocks_another_after_completion(): void
    {
        $url = 'https://checkout.stripe.com/c/pay/first';
        $session = ['id' => 'cs_first', 'mode' => 'subscription', 'status' => 'open', 'url' => $url];
        $completed = [...$session, 'status' => 'complete', 'subscription' => 'sub_first'];
        Http::preventStrayRequests();
        Http::fake([
            'api.stripe.com/v1/checkout/sessions/cs_first' => Http::sequence()->push($session)->push($session)->push($completed),
            'api.stripe.com/v1/checkout/sessions' => Http::response($session),
        ]);

        $this->actingAs(User::factory()->create());
        $checkout = route('premium.checkout');
        $this->post($checkout, ['plan' => 'monthly'])->assertRedirect($url);
        $this->post($checkout, ['plan' => 'monthly'])->assertRedirect($url);
        $this->post($checkout, ['plan' => 'yearly'])->assertConflict();
        $this->post($checkout, ['plan' => 'monthly'])->assertConflict();

        $posts = Http::recorded(fn (ClientRequest $request) => $request->method() === 'POST');
        $this->assertCount(1, $posts);
    }

    public function test_subscription_checkout_can_start_again_after_stripe_expires_the_previous_session(): void
    {
        $firstUrl = 'https://checkout.stripe.com/c/pay/first';
        $newUrl = 'https://checkout.stripe.com/c/pay/new';
        Http::preventStrayRequests();
        Http::fake([
            'api.stripe.com/v1/checkout/sessions/cs_first' => Http::response([
                'id' => 'cs_first', 'mode' => 'subscription', 'status' => 'expired',
            ]),
            'api.stripe.com/v1/checkout/sessions' => Http::sequence()
                ->push(['id' => 'cs_first', 'url' => $firstUrl])
                ->push(['id' => 'cs_new', 'url' => $newUrl]),
        ]);

        $this->actingAs(User::factory()->create());
        $checkout = route('premium.checkout');
        $this->post($checkout, ['plan' => 'monthly'])->assertRedirect($firstUrl);
        $this->post($checkout, ['plan' => 'yearly'])->assertRedirect($newUrl);

        $posts = Http::recorded(fn (ClientRequest $request) => $request->method() === 'POST')->values();
        $this->assertNotSame($posts[0][0]->header('Idempotency-Key'), $posts[1][0]->header('Idempotency-Key'));
    }

    public function test_subscription_checkout_retries_with_the_same_stripe_key_and_original_price(): void
    {
        $url = 'https://checkout.stripe.com/c/pay/retried';
        Http::preventStrayRequests();
        Http::fake(['api.stripe.com/v1/checkout/sessions' => Http::sequence()
            ->pushStatus(502)
            ->push(['id' => 'cs_retried', 'url' => $url])]);

        $this->actingAs(User::factory()->create());
        $checkout = route('premium.checkout');
        $this->post($checkout, ['plan' => 'monthly'])->assertServerError();
        config(['premium.amounts.monthly' => '19.90']);
        $this->post($checkout, ['plan' => 'monthly'])->assertRedirect($url);

        $posts = Http::recorded();
        $this->assertCount(2, $posts);
        $this->assertNotEmpty($posts[0][0]->header('Idempotency-Key'));
        $this->assertSame($posts[0][0]->header('Idempotency-Key'), $posts[1][0]->header('Idempotency-Key'));
        $this->assertSame($posts[0][0]->body(), $posts[1][0]->body());
    }

    public function test_confirmed_checkout_can_start_a_new_subscription_only_after_cancellation(): void
    {
        $firstUrl = 'https://checkout.stripe.com/c/pay/first';
        $nextUrl = 'https://checkout.stripe.com/c/pay/next';
        $user = User::factory()->create();
        Http::preventStrayRequests();
        Http::fake(['api.stripe.com/v1/checkout/sessions' => Http::sequence()
            ->push(['id' => 'cs_first', 'url' => $firstUrl])
            ->push(['id' => 'cs_next', 'url' => $nextUrl])]);

        $this->actingAs($user)->post(route('premium.checkout'), ['plan' => 'monthly'])->assertRedirect($firstUrl);
        $checkoutKey = Http::recorded()->first()[0]->header('Idempotency-Key')[0];
        $event = $this->event($user);
        $event['data']['object']['metadata']['premium_checkout_key'] = $checkoutKey;
        $this->signedEvent($event)->assertOk();
        $this->post(route('premium.checkout'), ['plan' => 'yearly'])->assertForbidden();

        $event['id'] = 'evt_cancel';
        $event['type'] = 'customer.subscription.deleted';
        $event['created']++;
        $event['data']['object']['status'] = 'canceled';
        $this->signedEvent($event)->assertOk();
        $this->post(route('premium.checkout'), ['plan' => 'yearly'])->assertRedirect($nextUrl);
    }

    public function test_one_time_support_is_independent_of_subscription_and_does_not_grant_premium(): void
    {
        config([
            'premium.enabled' => false,
            'premium.donations_enabled' => true,
            'premium.currency' => 'EUR',
            'premium.donation_amounts.medium' => '12.50',
        ]);
        $user = User::factory()->create(['premium_status' => 'active']);
        Http::preventStrayRequests();
        Http::fake(['api.stripe.com/v1/checkout/sessions' => Http::response([
            'id' => 'cs_donation',
            'url' => 'https://checkout.stripe.com/c/pay/donation',
        ])]);

        $this->actingAs($user)->get(route('premium.index'))
            ->assertOk()->assertSee('Apoio avulso, sem assinatura')->assertSee('€ 12,50');
        $this->post(route('premium.donate'), ['option' => 'medium'])
            ->assertRedirect('https://checkout.stripe.com/c/pay/donation');

        Http::assertSent(fn (ClientRequest $request) => str_contains($request->body(), 'mode=payment')
            && str_contains($request->body(), 'unit_amount%5D=1250')
            && str_contains($request->body(), 'currency%5D=eur')
            && str_contains($request->body(), 'Apoio+avulso')
            && ! str_contains($request->body(), 'recurring')
            && ! str_contains($request->body(), 'subscription_data'));
        $this->assertSame('active', $user->fresh()->premium_status);
        $this->assertNull($user->fresh()->stripe_customer_id);
    }

    public function test_one_time_support_rejects_unavailable_and_tampered_amounts(): void
    {
        $this->post(route('premium.donate'), ['option' => 'small'])->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create());
        Http::preventStrayRequests();
        Http::fake();

        $this->post(route('premium.donate'), ['option' => '100000'])->assertInvalid(['option']);
        $this->post(route('premium.donate'), ['option' => 'small'])->assertNotFound();

        config(['premium.donations_enabled' => true, 'premium.donation_amounts.small' => null]);
        $this->post(route('premium.donate'), ['option' => 'small'])->assertNotFound();

        config(['premium.stripe_secret' => null]);
        $this->post(route('premium.donate'), ['option' => 'medium'])->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_one_time_checkout_rejects_untrusted_stripe_redirects(): void
    {
        config(['premium.donations_enabled' => true]);
        Http::preventStrayRequests();
        Http::fake(['api.stripe.com/v1/checkout/sessions' => Http::response([
            'url' => 'https://checkout.stripe.com.attacker.example/pay',
        ])]);

        $this->actingAs(User::factory()->create())
            ->post(route('premium.donate'), ['option' => 'large'])
            ->assertStatus(500);
    }

    public function test_other_amounts_and_foreign_customers_cannot_grant_access(): void
    {
        $user = User::factory()->create();
        $event = $this->event($user);
        $event['data']['object']['items']['data'][0]['price']['unit_amount'] = 100;
        $this->signedEvent($event)->assertOk();
        $this->assertFalse($user->fresh()->hasPremium());

        $other = User::factory()->create(['stripe_customer_id' => 'cus_other']);
        $event = $this->event($other);
        $event['created']++;
        $event['data']['object']['customer'] = 'cus_test';
        $this->signedEvent($event)->assertOk();
        $this->assertFalse($other->fresh()->hasPremium());
    }

    public function test_webhook_uses_current_stripe_state_instead_of_a_delayed_event_payload(): void
    {
        $user = User::factory()->create();
        $event = $this->event($user);
        $current = $event['data']['object'];
        $current['status'] = 'canceled';

        $this->signedEvent($event, $current)->assertOk();
        $this->assertFalse($user->fresh()->hasPremium());
    }

    public function test_changing_admin_price_does_not_remove_an_existing_subscription(): void
    {
        $user = User::factory()->create();
        $event = $this->event($user);
        config(['premium.amounts.monthly' => '19.90', 'premium.currency' => 'EUR']);

        $this->signedEvent($event)->assertOk();
        $this->assertTrue($user->fresh()->hasPremium());
    }

    public function test_previous_stripe_price_id_subscriptions_keep_their_access(): void
    {
        config(['premium.legacy_prices.monthly' => 'price_existing']);
        $user = User::factory()->create();
        $event = $this->event($user);
        $event['data']['object']['metadata'] = ['user_id' => (string) $user->id];
        $event['data']['object']['items']['data'] = [['price' => ['id' => 'price_existing']]];

        $this->signedEvent($event)->assertOk();
        $this->assertTrue($user->fresh()->hasPremium());
    }

    public function test_free_profile_remains_usable_and_theme_cannot_be_forged(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->post(route('profile.update'), [
            'name' => $user->name, 'email' => $user->email, 'bio' => 'Olá',
        ])->assertRedirect(route('profile.show'));
        $this->assertSame('Olá', $user->fresh()->bio);
        $this->post(route('profile.update'), [
            'name' => $user->name, 'email' => $user->email, 'profile_theme' => 'sunset',
        ])->assertForbidden();
        $this->post(route('profile.update'), [
            'name' => $user->name, 'email' => $user->email, 'profile_theme' => 'inventado',
        ])->assertInvalid(['profile_theme']);
    }

    public function test_premium_cosmetics_are_optional_and_revert_visually_after_access_expires(): void
    {
        $user = User::factory()->create(['premium_status' => 'active']);
        $this->actingAs($user)->post(route('profile.update'), [
            'name' => $user->name, 'email' => $user->email,
            'profile_frame' => 'gold', 'profile_accent' => 'mint',
            'show_premium_badge' => '0',
        ])->assertRedirect(route('profile.show'));
        $this->get(route('profile.show'))->assertSee('border-amber-400')
            ->assertSee('text-teal-300')->assertDontSee('Apoiador premium');

        $user->refresh()->premium_status = 'canceled';
        $user->save();
        $this->get(route('profile.show'))->assertDontSee('border-amber-400');
        $this->post(route('profile.update'), [
            'name' => $user->name, 'email' => $user->email,
            'profile_frame' => 'violet',
        ])->assertForbidden();
        $this->post(route('profile.update'), [
            'name' => $user->name, 'email' => $user->email,
            'profile_accent' => 'unknown',
        ])->assertInvalid(['profile_accent']);
    }

    public function test_public_premium_highlight_respects_the_badge_preference_on_each_surface(): void
    {
        $user = User::factory()->create([
            'handle' => 'apoiador',
            'premium_status' => 'active',
            'show_premium_badge' => true,
        ]);
        $post = Post::factory()->create(['author_id' => $user->id]);
        Comic::factory()->create(['user_id' => $user->id]);
        $profile = route('profile.public.show.username', ['username' => $user->handleName()]);
        $postUrl = route('posts.show', $post);
        $comics = route('comics.index');

        $this->get($profile)->assertOk()->assertSee('Apoiador premium');
        $this->get($postUrl)->assertOk()->assertSee('Apoiador premium');
        $this->get($comics)->assertOk()->assertSee('Apoiador premium');
        $this->withUnencryptedCookie('comics_layout', 'list')->get($comics)
            ->assertOk()->assertSee('data-comic-list', false)->assertSee('Apoiador premium');

        $user->update(['show_premium_badge' => false]);

        $this->get($profile)->assertOk()->assertDontSee('Apoiador premium')->assertDontSee('premium-highlight');
        $this->get($postUrl)->assertOk()->assertDontSee('Apoiador premium')->assertDontSee('premium-highlight');
        $this->get($comics)->assertOk()->assertDontSee('Apoiador premium')->assertDontSee('premium-highlight');
        $this->withUnencryptedCookie('comics_layout', 'grid')->get($comics)
            ->assertOk()->assertDontSee('Apoiador premium')->assertDontSee('premium-highlight');
    }

    public function test_premium_owner_can_choose_a_collection_comic_as_cover_without_locking_free_cover(): void
    {
        $owner = User::factory()->create(['premium_status' => 'active']);
        $collection = Collection::create(['name' => 'Capas', 'user_id' => $owner->id, 'is_public' => true]);
        $first = Comic::factory()->create();
        $second = Comic::factory()->create();
        $outsider = Comic::factory()->create();
        $collection->comics()->attach([$first->id => ['order' => 0], $second->id => ['order' => 1]]);

        $this->actingAs($owner)->put(route('collections.update', $collection), [
            'name' => $collection->name, 'premium_cover_comic_id' => $outsider->id,
        ])->assertInvalid(['premium_cover_comic_id']);
        $this->assertNull($collection->fresh()->premium_cover_comic_id);

        $this->put(route('collections.update', $collection), [
            'name' => $collection->name, 'premium_cover_comic_id' => $second->id,
        ])->assertRedirect();
        $this->assertSame($second->id, $collection->fresh()->coverComic()->id);
        $withCachedCover = $collection->fresh();
        Collection::attachCovers([$withCachedCover]);
        $this->assertSame($second->id, $withCachedCover->coverComic()->id);

        $owner->premium_status = 'canceled';
        $owner->save();
        $this->assertSame($first->id, $collection->fresh()->coverComic()->id);
        $withCachedCover = $collection->fresh();
        Collection::attachCovers([$withCachedCover]);
        $this->assertSame($first->id, $withCachedCover->coverComic()->id);
        $this->put(route('collections.update', $collection), [
            'name' => $collection->name, 'premium_cover_comic_id' => $second->id,
        ])->assertForbidden();
    }

    public function test_billing_portal_requires_a_linked_customer_and_sends_only_its_identifier(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->post(route('premium.portal'))->assertNotFound();

        $user->stripe_customer_id = 'cus_portal';
        $user->save();
        Http::preventStrayRequests();
        Http::fake(['api.stripe.com/v1/billing_portal/sessions' => Http::response([
            'url' => 'https://billing.stripe.com/p/session',
        ])]);

        config(['services.stripe.enabled' => false]);
        $this->get(route('premium.index'))->assertOk()->assertSee('Gerenciar ou cancelar assinatura na Stripe');
        $this->post(route('premium.portal'))->assertRedirect('https://billing.stripe.com/p/session');
        Http::assertSent(fn (ClientRequest $request) => str_contains($request->body(), 'cus_portal'));
    }

    /**
     * @return array<string, mixed>
     */
    private function event(User $user): array
    {
        return [
            'id' => 'evt_created',
            'type' => 'customer.subscription.created',
            'created' => time() - 10,
            'data' => ['object' => [
                'id' => 'sub_test',
                'customer' => 'cus_test',
                'status' => 'active',
                'metadata' => [
                    'user_id' => (string) $user->id,
                    'premium_plan' => 'monthly',
                    'premium_amount' => '990',
                    'premium_currency' => 'brl',
                ],
                'items' => ['data' => [[
                    'quantity' => 1,
                    'price' => ['unit_amount' => 990, 'currency' => 'brl', 'recurring' => ['interval' => 'month']],
                ]]],
            ]],
        ];
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function signedEvent(array $event, ?array $currentSubscription = null): TestResponse
    {
        $this->stripeSubscription = $currentSubscription ?? $event['data']['object'];
        if (! $this->stripeWebhookFaked) {
            Http::preventStrayRequests();
            Http::fake(['api.stripe.com/v1/subscriptions/*' => fn () => Http::response($this->stripeSubscription)]);
            $this->stripeWebhookFaked = true;
        }
        $body = json_encode($event, JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, 'whsec_example');

        return $this->call('POST', route('stripe.webhook'), [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => 't='.$timestamp.',v1='.$signature,
            'CONTENT_TYPE' => 'application/json',
        ], $body);
    }
}
