<?php

namespace Tests\Feature;

use App\Models\PremiumGift;
use App\Models\SupportPayment;
use App\Models\User;
use App\Services\CashWallet;
use App\Services\CashWalletGateway;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminMonetizationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        $this->artisan('migrate');
    }

    public function test_monetization_dashboard_is_only_available_to_administrators(): void
    {
        $url = route('admin.monetization');
        $save = route('admin.monetization.working-capital');
        $this->get($url)->assertRedirect(route('login'));
        $this->post($save)->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->get($url)->assertRedirect('/');
        $this->post($save)->assertRedirect('/');
    }

    public function test_working_capital_reports_the_shortfall_against_live_wallet_commitments(): void
    {
        $admin = User::factory()->create(['admin_level' => 1]);
        $gateway = $this->mock(CashWalletGateway::class);
        $gateway->allows('livemode')->andReturn(true);
        $gateway->allows('identifier')->andReturn('wallet:live');
        $cash = $this->mock(CashWallet::class);
        $cash->allows('gateways')->andReturn(['wallet:live' => $gateway]);
        $cash->allows('rates')->andReturn(['cents_per_cash' => 125]);

        DB::table('cash_wallets')->insert([
            ['user_id' => $admin->id, 'gateway' => 'wallet:live', 'purchased' => 500, 'reserved' => 300, 'earned' => 100, 'withdrawing' => 100],
            ['user_id' => $admin->id, 'gateway' => 'wallet:sandbox', 'purchased' => 8000, 'reserved' => 0, 'earned' => 0, 'withdrawing' => 0],
        ]);

        $dashboard = route('admin.monetization', ['month' => '2026-11', 'environment' => 'sandbox']);
        $save = route('admin.monetization.working-capital');
        $amounts = ['bank' => '20,50', 'provider' => '5.50', 'expenses' => '15', 'buffer' => '4,5'];
        $this->actingAs($admin)->from($dashboard)->post($save, $amounts)->assertRedirect($dashboard);

        $this->get($dashboard)->assertOk()
            ->assertSeeText('R$ 26,00')->assertSeeText('R$ 32,00')->assertSeeText('Faltam R$ 6,00')
            ->assertSeeText('R$ 12,50')->assertSeeText('R$ 1,25')
            ->assertSeeText('Última atualização:');

        $this->from($dashboard)->post($save, array_replace($amounts, ['bank' => '1.000,00']))
            ->assertSessionHasErrors('bank');
        $this->get($dashboard)->assertOk()->assertSeeText('Faltam R$ 6,00');

        $this->from($dashboard)->post($save, array_replace($amounts, ['bank' => '27,50']))->assertRedirect($dashboard);
        $this->get($dashboard)->assertOk()->assertSeeText('R$ 1,00 acima da meta');
    }

    public function test_working_capital_flags_the_target_as_partial_without_a_live_gateway(): void
    {
        $this->actingAs(User::factory()->create(['admin_level' => 1]))
            ->get(route('admin.monetization'))->assertOk()
            ->assertSeeText('Caixa disponível')->assertSeeText('Não informado')
            ->assertSeeText('Subtotal da meta (sem carteira)');
    }

    public function test_dashboard_separates_currencies_and_counts_only_payments_in_the_selected_month(): void
    {
        $start = '2026-12-01 00:00:00';
        foreach ([
            ['subscription', 'brl', 2000, $start, null],
            ['donation', 'BRL', 1000, '2026-12-31 23:59:59', null],
            ['donation', 'usd', 400, $start, null],
            ['donation', 'brl', 90000, $start, '2027-01-02 00:00:00'],
            ['donation', 'brl', 80000, '2027-01-01 00:00:00', null],
            ['subscription', 'brl', 70000, null, null],
        ] as [$kind, $currency, $cents, $paidAt, $refundedAt]) {
            SupportPayment::query()->create([
                'kind' => $kind, 'currency' => $currency, 'amount_cents' => $cents,
                'paid_at' => $paidAt, 'refunded_at' => $refundedAt,
            ]);
        }
        foreach ([[1200, null], [60000, $start]] as [$amount, $revoked]) {
            PremiumGift::query()->create([
                'months' => 1, 'currency' => 'brl', 'amount_cents' => $amount,
                'paid_at' => $start, 'revoked_at' => $revoked,
            ]);
        }

        foreach ([[true, 5000, 500, 80], [false, 3000, 300, 0]] as [$live, $gross, $commission, $returned]) {
            DB::table('creator_tips')->insert([
                'id' => (string) Str::uuid(), 'livemode' => $live, 'stripe_account_id' => 'acct_creator',
                'amount_cents' => $gross, 'quoted_commission_cents' => $commission, 'commission_cents' => $commission,
                'commission_refunded_cents' => $returned, 'paid_at' => $start,
            ]);
        }

        $this->actingAs(User::factory()->create(['admin_level' => 1]));
        $this->get(route('admin.monetization', ['month' => '2026-12']))
            ->assertOk()->assertSeeText('BRL 42,00 em apoios registrados')->assertSeeText('USD 4,00 em apoios registrados')
            ->assertSeeText('Assinaturas Premium')->assertSeeText('Apoios avulsos')->assertSeeText('Presentes Premium')
            ->assertSeeText('R$ 50,00')->assertSeeText('R$ 4,20')->assertDontSeeText('R$ 30,00');

        $sandbox = ['month' => '2026-12', 'environment' => 'sandbox'];
        $this->get(route('admin.monetization', $sandbox))
            ->assertOk()->assertSeeText('R$ 30,00')->assertDontSeeText('R$ 50,00')
            ->assertSee(route('admin.creator-tips.report', $sandbox))
            ->assertSeeText('BRL 42,00 em apoios registrados');
    }
}
