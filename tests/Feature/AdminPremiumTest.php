<?php

namespace Tests\Feature;

use App\Models\PremiumGift;
use App\Models\PremiumSetting;
use App\Models\SupportPayment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminPremiumTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite']);
        config(['database.connections.sqlite.database' => ':memory:']);
        $this->artisan('migrate');
    }

    public function test_only_admins_can_access_premium_settings(): void
    {
        $this->get(route('admin.premium.index'))->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->get(route('admin.premium.index'))->assertRedirect('/');
        $this->post(route('admin.premium.update'), ['enabled' => '1'])->assertRedirect('/');
        $this->assertDatabaseCount('premium_settings', 0);

        $this->actingAs(User::factory()->create(['admin_level' => 1]))
            ->get(route('admin.premium.index'))
            ->assertOk()
            ->assertSee('Oferecer apoio premium')
            ->assertSee('Exigir premium para novos banners')
            ->assertSee('Pré-estreia de 1 mês para apoiadores')
            ->assertSee('Oferecer apoio avulso sem assinatura')
            ->assertSee('Meta mensal de apoio')
            ->assertSee('Moeda da cobrança')
            ->assertSee('Valor mensal em dinheiro')
            ->assertSee('não em centavos');
    }

    public function test_admin_can_change_offer_benefits_currency_and_amounts_without_storing_secrets(): void
    {
        $admin = User::factory()->create(['admin_level' => 1]);
        config([
            'services.stripe.enabled' => true,
            'premium.stripe_secret' => 'sk_test_sensitive',
            'premium.stripe_webhook_secret' => 'whsec_sensitive',
        ]);

        $this->actingAs($admin)->post(route('admin.premium.update'), [
            'enabled' => '1',
            'profile_themes' => '1',
            'forum_banners' => '1',
            'early_access' => '1',
            'donations_enabled' => '1',
            'gifts_enabled' => '1',
            'currency' => 'BRL',
            'monthly_amount' => '9,90',
            'yearly_amount' => '',
            'donation_small_amount' => '5,00',
            'donation_medium_amount' => '10,00',
            'donation_large_amount' => '25,00',
            'operating_cost_amount' => '120,00',
            'donation_goal_amount' => '250,00',
        ])->assertRedirect(route('admin.premium.index'))->assertSessionHas('success');

        $this->assertTrue(config('premium.enabled'));
        $this->assertTrue(config('premium.forum_banners'));
        $this->assertSame('BRL', config('premium.currency'));
        $this->assertSame('9.90', config('premium.amounts.monthly'));
        $this->assertNull(config('premium.amounts.yearly'));
        $this->assertDatabaseHas('premium_settings', ['key' => 'monthly_amount', 'value' => '9.90']);
        $this->assertDatabaseCount('premium_settings', 14);
        $this->assertTrue(config('premium.donations_enabled'));
        $this->assertSame('5.00', config('premium.donation_amounts.small'));
        $this->assertSame('120.00', config('premium.operating_cost_amount'));
        $this->assertDatabaseHas('premium_settings', ['key' => 'donation_small_amount', 'value' => '5.00']);
        $this->assertDatabaseHas('premium_settings', ['key' => 'donation_goal_amount', 'value' => '250.00']);
        $this->assertFalse(PremiumSetting::query()->where('value', 'sk_test_sensitive')->exists());
        $this->get(route('premium.index'))->assertOk()->assertSee('R$ 9,90')->assertDontSee('Apoio anual');

        config(['premium.enabled' => false, 'premium.amounts.monthly' => null]);
        PremiumSetting::applyToConfig();
        $this->assertTrue(config('premium.enabled'));
        $this->assertSame('9.90', config('premium.amounts.monthly'));
    }

    public function test_invalid_price_is_not_saved_and_disabling_offer_does_not_remove_existing_access(): void
    {
        $admin = User::factory()->create(['admin_level' => 1]);
        $subscriber = User::factory()->create(['premium_status' => 'active', 'profile_theme' => 'aurora']);

        $this->actingAs($admin)->post(route('admin.premium.update'), [
            'enabled' => '1', 'profile_themes' => '1', 'forum_banners' => '0', 'early_access' => '1',
            'donations_enabled' => '0', 'gifts_enabled' => '0',
            'currency' => 'BRL', 'monthly_amount' => '0,01',
        ])->assertInvalid(['monthly_amount']);
        $this->assertDatabaseCount('premium_settings', 0);

        $this->post(route('admin.premium.update'), [
            'enabled' => '0', 'profile_themes' => '1', 'forum_banners' => '0', 'early_access' => '1',
            'donations_enabled' => '0', 'gifts_enabled' => '0',
            'currency' => 'BRL', 'monthly_amount' => '',
        ])->assertRedirect(route('admin.premium.index'));
        $this->assertFalse(config('premium.enabled'));
        $this->assertTrue($subscriber->fresh()->hasPremium());
        $this->assertSame('aurora', $subscriber->fresh()->profileTheme());
    }

    public function test_currency_and_amount_inputs_must_be_supported_monetary_values(): void
    {
        $this->actingAs(User::factory()->create(['admin_level' => 1]));
        $settings = [
            'enabled' => '1', 'profile_themes' => '1', 'forum_banners' => '0', 'early_access' => '1',
            'donations_enabled' => '1',
            'gifts_enabled' => '1',
            'currency' => 'XYZ', 'monthly_amount' => '9,999', 'yearly_amount' => '-10',
            'donation_small_amount' => '-5',
            'operating_cost_amount' => '0,00',
            'donation_goal_amount' => '-99',
        ];

        $this->post(route('admin.premium.update'), $settings)
            ->assertInvalid(['currency', 'monthly_amount', 'yearly_amount', 'donation_small_amount', 'operating_cost_amount', 'donation_goal_amount']);
        $this->assertDatabaseCount('premium_settings', 0);
    }

    public function test_navbar_caches_confirmed_live_community_support_in_the_current_month_and_currency(): void
    {
        config([
            'cache.default' => 'array',
            'services.stripe.enabled' => true,
            'premium.currency' => 'BRL',
            'premium.donations_enabled' => true,
            'premium.donation_goal_amount' => '100.00',
            'premium.stripe_secret' => 'sk_live_example',
            'premium.stripe_webhook_secret' => 'whsec_example',
        ]);
        $this->travelTo(now('UTC')->setDate(2026, 12, 1)->setTime(0, 0));
        $currentMonth = now('UTC');
        foreach ([
            ['cs_live_valid', 'donation', 'brl', 400, $currentMonth, null],
            ['cs_test_sandbox', 'donation', 'brl', 9000, $currentMonth, null],
            ['cs_live_refunded', 'donation', 'brl', 8000, $currentMonth, $currentMonth],
            ['cs_live_subscription', 'subscription', 'brl', 7000, $currentMonth, null],
            ['cs_live_other_currency', 'donation', 'usd', 6000, $currentMonth, null],
            ['cs_live_pending', 'donation', 'brl', 5000, null, null],
            ['cs_live_prior_month', 'donation', 'brl', 3000, $currentMonth->copy()->subSecond(), null],
        ] as [$id, $kind, $currency, $amount, $paidAt, $refundedAt]) {
            SupportPayment::query()->create([
                'stripe_session_id' => $id, 'kind' => $kind, 'currency' => $currency,
                'amount_cents' => $amount, 'paid_at' => $paidAt, 'refunded_at' => $refundedAt,
            ]);
        }
        foreach ([[true, 200], [false, 90000], [null, 90000]] as [$live, $amount]) {
            SupportPayment::query()->create([
                'kind' => 'subscription', 'currency' => 'brl', 'livemode' => $live,
                'amount_cents' => $amount, 'paid_at' => $currentMonth,
            ]);
        }
        PremiumGift::query()->create([
            'months' => 1, 'stripe_session_id' => 'cs_live_gift', 'currency' => 'brl',
            'amount_cents' => 100, 'paid_at' => $currentMonth,
        ]);
        foreach ([[true, 500, 200, 0], [false, 90000, 0, 0], [true, 80000, 0, 80000]] as [$live, $amount, $refunded, $disputed]) {
            DB::table('creator_tips')->insert([
                'id' => (string) Str::uuid(), 'livemode' => $live, 'stripe_account_id' => 'acct_creator',
                'amount_cents' => $amount, 'quoted_commission_cents' => 50, 'paid_at' => $currentMonth,
                'refunded_cents' => $refunded, 'disputed_cents' => $disputed,
            ]);
        }

        $url = route('premium.index');
        $this->actingAs(User::factory()->create())->get($url)->assertOk()
            ->assertSee('value="1000" max="10000"', false)->assertSeeText('R$ 10,00 / R$ 100,00')
            ->assertSee($url.'#apoio-avulso');

        SupportPayment::query()->where('stripe_session_id', 'cs_live_valid')->update(['amount_cents' => 12000]);
        $this->get($url)->assertOk()->assertSeeText('R$ 10,00 / R$ 100,00');
        $this->travel(121)->seconds();
        $this->get($url)->assertOk()
            ->assertSee('value="10000" max="10000"', false)->assertSeeText('R$ 126,00 / R$ 100,00');

        $this->travelTo($currentMonth->copy()->addMonth());
        $this->get($url)->assertOk()->assertSeeText('R$ 0,00 / R$ 100,00');
        config(['premium.donation_goal_amount' => null]);
        $this->get($url)->assertOk()->assertDontSee('data-donation-goal', false);
    }

    public function test_old_stripe_price_ids_remain_available_to_verify_existing_subscriptions(): void
    {
        config(['premium.amounts.monthly' => null]);
        PremiumSetting::query()->create(['key' => 'monthly_price', 'value' => 'price_existing']);
        PremiumSetting::applyToConfig();

        $this->assertSame('price_existing', config('premium.legacy_prices.monthly'));
        $this->assertNull(config('premium.amounts.monthly'));
    }

    public function test_admin_can_disable_only_the_premium_early_access_window(): void
    {
        $this->actingAs(User::factory()->create(['admin_level' => 1]))
            ->post(route('admin.premium.update'), [
                'enabled' => '1', 'profile_themes' => '1', 'forum_banners' => '0',
                'donations_enabled' => '0', 'gifts_enabled' => '0',
                'early_access' => '0', 'currency' => 'BRL',
                'monthly_amount' => '9,90', 'yearly_amount' => '',
            ])->assertRedirect(route('admin.premium.index'));

        $this->assertFalse(config('premium.early_access'));
        $this->assertDatabaseHas('premium_settings', ['key' => 'early_access', 'value' => '0']);
    }
}
