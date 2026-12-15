<?php

namespace Tests\Feature;

use App\Models\PremiumSetting;
use App\Models\User;
use App\Services\CashWallet;
use App\Services\CashWalletGateway;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminManualPayoutTest extends TestCase
{
    private const LIVE_ACCOUNT = 'stripe:live:acctProduction';

    private const PIX_ID = 'E12345678202612151637ABCDEFGHIJK';

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        $this->artisan('migrate');
        $this->app->instance('env', 'production');
        $this->withoutMiddleware(ValidateCsrfToken::class);
        PremiumSetting::query()->create([
            'key' => CashWallet::SETTINGS,
            'value' => json_encode(['cents_per_cash' => 125, 'site_withdrawal_bps' => 1000, 'site_withdrawal_fixed' => 0], JSON_THROW_ON_ERROR),
        ]);
    }

    public function test_manual_payouts_are_visible_and_writable_only_to_administrators(): void
    {
        $member = User::factory()->create();
        $wallet = $this->wallet($member);
        $page = route('admin.monetization.payouts.index');
        $reserve = route('admin.monetization.payouts.store', $wallet);

        $this->get($page)->assertRedirect(route('login'));
        $this->post($reserve, ['units' => 400])->assertRedirect(route('login'));
        $this->actingAs($member)->get($page)->assertRedirect('/');
        $this->post($reserve, ['units' => 400])->assertRedirect('/');
        $this->assertDatabaseCount('cash_operations', 0);
    }

    public function test_manual_pix_reserves_and_settles_only_earned_funds_once(): void
    {
        $admin = User::factory()->create(['admin_level' => 1]);
        $member = User::factory()->create(['name' => 'Tradutora Exemplo']);
        $wallet = $this->wallet($member);
        $testWallet = $this->wallet(User::factory()->create(['name' => 'Saldo de Teste']), 'stripe:test:acctSandbox');
        $gateway = $this->mock(CashWalletGateway::class);
        $gateway->allows('livemode')->andReturnTrue();
        $gateway->allows('identifier')->andReturn(self::LIVE_ACCOUNT);
        $gateway->shouldNotReceive('withdraw');
        $this->actingAs($admin);

        $this->get(route('admin.monetization.payouts.index'))->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->assertSeeText('Tradutora Exemplo')->assertDontSeeText('Saldo de Teste');
        $this->post(route('admin.monetization.payouts.store', $testWallet), ['units' => 400])->assertConflict();
        $operation = $this->reserve($wallet);
        $this->post(route('admin.monetization.payouts.store', $wallet), ['units' => 400])->assertConflict();
        $this->assertDatabaseHas('cash_wallets', ['id' => $wallet, 'earned' => 0, 'withdrawing' => 400, 'purchased' => 950]);
        $this->get(route('admin.monetization.payouts.index'))->assertSeeText('R$ 4,50');
        $this->travel(10)->minutes();
        $this->assertSame(0, app(CashWallet::class)->reconcilePendingWithdrawals());
        $this->actingAs($member)->post(route('cash.execute', $operation))->assertConflict();
        $this->actingAs($admin);

        $confirm = route('admin.monetization.payouts.confirm', $operation);
        $this->post($confirm, ['reference' => 'inválido'])->assertInvalid(['reference']);
        $this->post($confirm, ['reference' => self::PIX_ID])->assertRedirect(route('admin.monetization.payouts.index'));
        $this->post($confirm, ['reference' => self::PIX_ID])->assertRedirect(route('admin.monetization.payouts.index'));

        $this->assertDatabaseHas('cash_operations', [
            'id' => $operation, 'status' => 'complete', 'is_manual' => true,
            'manual_operator_id' => $admin->id, 'manual_pix_reference' => self::PIX_ID,
        ]);
        $this->assertDatabaseHas('cash_wallets', ['id' => $wallet, 'earned' => 0, 'withdrawing' => 0, 'purchased' => 950]);
        $this->assertDatabaseCount('cash_entries', 2);
    }

    public function test_provider_withdrawals_cannot_be_marked_as_manual(): void
    {
        $admin = User::factory()->create(['admin_level' => 1]);
        $wallet = $this->wallet(User::factory()->create(['name' => 'Saque em conciliação']));
        $operation = (string) Str::uuid();
        DB::table('cash_operations')->insert([
            'id' => $operation, 'cash_wallet_id' => $wallet, 'gateway' => self::LIVE_ACCOUNT,
            'kind' => 'withdrawal', 'status' => 'pending', 'units' => 50, 'created_at' => now(),
        ]);
        $this->actingAs($admin);

        $this->get(route('admin.monetization.payouts.index'))->assertOk()->assertSee($operation);
        $this->post(route('admin.monetization.payouts.store', $wallet), ['units' => 400])->assertConflict();
        $this->post(route('admin.monetization.payouts.confirm', $operation), ['reference' => self::PIX_ID])->assertNotFound();
        $this->assertDatabaseHas('cash_operations', ['id' => $operation, 'status' => 'pending', 'manual_pix_reference' => null]);
    }

    public function test_only_the_responsible_admin_can_release_an_unpaid_reservation_and_pix_ids_are_unique(): void
    {
        $admin = User::factory()->create(['admin_level' => 1]);
        $otherAdmin = User::factory()->create(['admin_level' => 1]);
        $firstWallet = $this->wallet(User::factory()->create());
        $secondWallet = $this->wallet(User::factory()->create());
        $this->actingAs($admin);
        $first = $this->reserve($firstWallet);
        $second = $this->reserve($secondWallet);
        $this->post(route('admin.monetization.payouts.confirm', $first), ['reference' => self::PIX_ID])->assertRedirect();

        $confirm = route('admin.monetization.payouts.confirm', $second);
        $cancel = route('admin.monetization.payouts.cancel', $second);
        $this->post($confirm, ['reference' => self::PIX_ID])->assertConflict();
        $this->actingAs($otherAdmin)->post($cancel, ['not_sent' => '1'])->assertForbidden();
        $this->actingAs($admin)->post($cancel)->assertInvalid(['not_sent']);
        $this->post($cancel, ['not_sent' => '1'])->assertRedirect(route('admin.monetization.payouts.index'));

        $this->assertDatabaseHas('cash_operations', ['id' => $second, 'status' => 'failed', 'manual_pix_reference' => null]);
        $this->assertDatabaseHas('cash_wallets', ['id' => $secondWallet, 'earned' => 400, 'withdrawing' => 0]);
    }

    private function wallet(User $member, string $account = self::LIVE_ACCOUNT): int
    {
        return DB::table('cash_wallets')->insertGetId([
            'user_id' => $member->id, 'gateway' => $account, 'earned' => 400, 'purchased' => 950,
        ]);
    }

    private function reserve(int $wallet): string
    {
        $this->post(route('admin.monetization.payouts.store', $wallet), ['units' => 400])
            ->assertRedirect(route('admin.monetization.payouts.index'));

        return DB::table('cash_operations')->where('cash_wallet_id', $wallet)->where('is_manual', true)->sole()->id;
    }
}
