<?php

namespace Tests\Feature;

use App\Models\BountySubmission;
use App\Models\Comic;
use App\Models\TranslationBounty;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Services\CashWallet;
use App\Services\CashWalletGateway;
use App\Services\StripeCashWalletGateway;
use App\Support\ImageStore;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

class CashWalletTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array']);
        config(['bounties.enabled' => true]);
        $this->artisan('migrate');
        Storage::fake('local');
    }

    public function test_paused_bounties_disable_cash_topups_but_accept_confirmations_for_existing_payments(): void
    {
        $this->gateway();
        $user = User::factory()->create();
        $this->actingAs($user);
        $operation = $this->post(route('cash.quote'), ['kind' => 'topup', 'amount' => '5,00'])->assertOk()->viewData('operation');
        $this->post(route('cash.execute', $operation->id))->assertRedirect('https://gateway.example/checkout');

        config(['bounties.enabled' => false]);
        $this->get(route('cash.index'))->assertOk()->assertSeeText('Novas recargas estão pausadas')
            ->assertDontSeeText('Recarregar Cash')->assertDontSeeText('Voltar ao pagamento')->assertSeeText('Sacar saldo ganho');
        $this->post(route('cash.quote'), ['kind' => 'topup', 'amount' => '5,00'])->assertServiceUnavailable();
        $this->post(route('cash.execute', $operation->id))->assertServiceUnavailable();
        $this->postJson(route('cash.webhook'), [
            'operation' => $operation->id, 'reference' => 'txn-before-pause', 'currency' => 'BRL', 'amount_cents' => 500,
        ], ['X-Test-Signature' => 'valid'])->assertNoContent();

        $this->assertSame(420, $this->balance($user, 'purchased'));
        $this->assertDatabaseCount('cash_operations', 1);
    }

    public function test_cash_is_unavailable_without_a_gateway_and_admin_controls_rates(): void
    {
        $user = User::factory()->create();
        $admin = User::factory()->create(['admin_level' => 1]);
        $this->actingAs($user)->get(route('cash.index'))->assertOk()->assertSee('Recargas e saques ainda não estão disponíveis.');
        $this->get(route('bounties.create'))->assertOk()->assertDontSee('Cash da carteira');
        $this->post(route('cash.quote'), ['kind' => 'topup', 'amount' => '5,00'])->assertServiceUnavailable();
        $this->post(route('admin.cash.update'), $this->rates())->assertRedirect('/');
        $this->actingAs($admin)->get(route('admin.cash.settings'))->assertOk()
            ->assertSee('Sem provedor compatível')->assertSeeText('10%');
        $this->post(route('admin.cash.update'), $this->rates())->assertRedirect();
        $this->post(route('admin.cash.update'), [...$this->rates(), 'cents_per_cash' => 200])->assertConflict();
    }

    public function test_switching_the_default_keeps_checkouts_and_webhooks_on_the_original_provider(): void
    {
        $this->gateway();
        $second = \Mockery::mock(CashWalletGateway::class);
        $second->allows('identifier')->andReturn('second:sandbox');
        $second->allows('livemode')->andReturnFalse();
        $second->allows('confirmedTopUp')->andReturnUsing(fn ($request) => $request->all());
        $second->expects('checkout')->once()->andReturn('https://second.example/checkout');
        $this->app->instance('test.cash.second', $second);
        $this->app->tag('test.cash.second', CashWallet::GATEWAY_TAG);
        config(['cash.provider_fees' => ['second:sandbox' => [
            'provider_topup_bps' => 0, 'provider_topup_fixed' => 10,
            'provider_withdrawal_bps' => 0, 'provider_withdrawal_fixed' => 0,
        ]]]);

        $user = User::factory()->create();
        $this->actingAs($user)->get(route('cash.index'))->assertOk()->assertSeeText('second:sandbox')->assertSeeText('wallet:sandbox');
        $first = $this->post(route('cash.quote'), ['kind' => 'topup', 'amount' => '5,00'])->assertOk()->viewData('operation');
        config(['cash.default_gateway' => 'second:sandbox']);
        $new = $this->post(route('cash.quote'), ['kind' => 'topup', 'amount' => '5,00'])->assertOk()
            ->assertSeeText('R$ 0,10')->viewData('operation');
        $this->post(route('cash.execute', $first->id))->assertRedirect('https://gateway.example/checkout');
        $this->post(route('cash.execute', $new->id))->assertRedirect('https://second.example/checkout');

        $webhook = route('cash.webhook.gateway', ['gateway' => 'second:sandbox']);
        $confirmation = ['operation' => $first->id, 'reference' => 'txn-first', 'currency' => 'BRL', 'amount_cents' => 500];
        $this->postJson($webhook, $confirmation)->assertConflict();
        $this->postJson(route('cash.webhook'), $confirmation, ['X-Test-Signature' => 'valid'])->assertNoContent();
        $this->postJson($webhook, array_replace($confirmation, ['operation' => $new->id, 'reference' => 'txn-second']))->assertNoContent();

        $this->assertSame(['second:sandbox' => 440, 'wallet:sandbox' => 420], DB::table('cash_wallets')
            ->where('user_id', $user->id)->orderBy('gateway')->pluck('purchased', 'gateway')->all());
    }

    public function test_stripe_checkout_credits_only_settled_topups_and_reconciles_signed_refunds_once(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        config(['services.stripe.enabled' => true]);
        $this->app->instance(CashWalletGateway::class, new StripeCashWalletGateway('acct_platform', 'sk_test_fake', 'whsec_cash_test'));
        $this->actingAs(User::factory()->create(['admin_level' => 1]))->post(route('admin.cash.update'), $this->rates())->assertRedirect();
        $user = User::factory()->create();
        $operation = $this->actingAs($user)->post(route('cash.quote'), ['kind' => 'topup', 'amount' => '5,00'])
            ->assertOk()->viewData('operation');
        $unconfirmed = $this->post(route('cash.quote'), ['kind' => 'topup', 'amount' => '5,00'])
            ->assertOk()->viewData('operation');
        $intent = [
            'id' => 'pi_payment', 'livemode' => false, 'status' => 'succeeded', 'currency' => 'brl',
            'amount_received' => 500, 'amount' => 500, 'metadata' => ['cash_topup' => $operation->id],
            'latest_charge' => ['id' => 'ch_charge', 'payment_intent' => 'pi_payment', 'amount_captured' => 500,
                'balance_transaction' => ['status' => 'pending']],
        ];
        $available = $intent;
        data_set($available, 'latest_charge.balance_transaction.status', 'available');
        $empty = ['data' => [], 'has_more' => false];
        $refunded = ['data' => [['charge' => 'ch_charge', 'currency' => 'brl', 'status' => 'succeeded', 'amount' => 250]], 'has_more' => false];
        Http::preventStrayRequests();
        Http::fake([
            'api.stripe.com/v1/account' => Http::response(['id' => 'acct_platform']),
            'api.stripe.com/v1/checkout/sessions' => Http::response([
                'livemode' => false, 'client_reference_id' => $operation->id, 'url' => 'https://checkout.stripe.com/sandbox',
            ]),
            'api.stripe.com/v1/payment_intents/pi_payment?*' => Http::sequence()->push($intent)->whenEmpty(Http::response($available)),
            'api.stripe.com/v1/payment_intents/search?*' => Http::response(['data' => [['id' => 'pi_payment']], 'has_more' => false]),
            'api.stripe.com/v1/refunds?*' => Http::sequence()->push($empty)->push($empty)->whenEmpty(Http::response($refunded)),
            'api.stripe.com/v1/disputes?*' => Http::response($empty),
        ]);

        $this->post(route('cash.execute', $operation->id))->assertRedirect('https://checkout.stripe.com/sandbox');
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/checkout/sessions')
            && $request->hasHeader('Idempotency-Key', 'cash-topup-'.$operation->id)
            && data_get($request->data(), 'payment_intent_data.metadata.cash_topup') === $operation->id);
        config(['services.stripe.enabled' => false]);
        $this->get(route('cash.index'))->assertSeeText('Consultar recarga')->assertDontSeeText('Voltar ao pagamento');
        $this->post(route('cash.quote'), ['kind' => 'topup', 'amount' => '5,00', 'gateway' => $operation->gateway])
            ->assertServiceUnavailable();
        $this->post(route('cash.execute', $unconfirmed->id))->assertServiceUnavailable();
        $this->post(route('cash.execute', $operation->id))->assertServiceUnavailable();
        $this->assertDatabaseHas('cash_operations', ['id' => $unconfirmed->id, 'status' => 'quoted']);
        Http::assertSentCount(2);
        $this->postJson(route('cash.webhook'), [])->assertBadRequest();
        $payment = ['type' => 'payment_intent.succeeded', 'data' => ['object' => ['id' => 'pi_payment']]];
        $this->stripeCashEvent($payment)->assertServiceUnavailable();
        $this->assertSame(0, $this->balance($user, 'purchased'));
        $refresh = route('cash.topup.refresh', $operation->id);
        $this->actingAs(User::factory()->create())->post($refresh)->assertNotFound();
        $this->actingAs($user)->post($refresh)->assertRedirect(route('cash.index'));
        $this->assertSame(420, $this->balance($user, 'purchased'));
        $refund = ['type' => 'refund.updated', 'data' => ['object' => ['payment_intent' => 'pi_payment']]];
        $this->stripeCashEvent($refund)->assertNoContent();
        $this->stripeCashEvent($refund)->assertNoContent();
        $this->assertSame(210, $this->balance($user, 'purchased'));
        $this->assertSame(1, DB::table('cash_operations')->where('kind', 'topup_reversal')->count());
    }

    public function test_stripe_cash_live_requires_activation_and_matching_credentials(): void
    {
        $this->app->instance('env', 'production');
        config([
            'services.stripe.enabled' => true,
            'cash.stripe_live' => [
                'enabled' => false, 'account' => 'acct_platform', 'secret' => 'sk_live_fake', 'webhook_secret' => 'whsec_cash_test',
            ],
        ]);
        $provider = new AppServiceProvider($this->app);
        $provider->register();
        $this->assertNull(app(CashWallet::class)->gateway());

        config(['cash.stripe_live.enabled' => true, 'cash.stripe_live.secret' => 'sk_test_fake']);
        $provider->register();
        $this->assertNull(app(CashWallet::class)->gateway());

        config(['cash.stripe_live.secret' => 'sk_live_fake']);
        $provider->register();
        $this->assertSame('stripe:live:acct_platform', app(CashWallet::class)->gateway()?->identifier());
        config(['services.stripe.enabled' => false]);
        $this->assertNull(app(CashWallet::class)->gateway());
        Http::preventStrayRequests();
        Http::fake(['api.stripe.com/v1/account' => Http::response(['id' => 'acct_platform'])]);
        $this->stripeCashEvent(['type' => 'payment_intent.succeeded'])->assertNoContent();
        Http::assertNothingSent();
    }

    public function test_stripe_withdrawal_recovers_a_previous_transfer_without_sending_it_again(): void
    {
        $gateway = new StripeCashWalletGateway('acct_platform', 'sk_test_fake', 'whsec_cash_test');
        $operation = (string) Str::uuid();
        $group = 'cash-withdrawal-'.$operation;
        $wallet = DB::table('cash_wallets')->insertGetId(['user_id' => User::factory()->create()->id, 'gateway' => $gateway->identifier()]);
        DB::table('cash_operations')->insert([
            'id' => $operation, 'gateway' => $gateway->identifier(), 'cash_wallet_id' => $wallet, 'kind' => 'withdrawal',
            'status' => 'pending', 'units' => 500, 'created_at' => now(),
        ]);
        $transfer = [
            'id' => 'tr_payout', 'livemode' => false, 'destination' => 'acct_translator', 'amount' => 450,
            'currency' => 'brl', 'transfer_group' => $group, 'amount_reversed' => 0,
        ];
        Http::preventStrayRequests();
        Http::fake([
            'api.stripe.com/v1/account' => Http::response(['id' => 'acct_platform']),
            'api.stripe.com/v1/transfers?*' => Http::sequence()->push(['data' => []])->push(['data' => []])->push(['data' => [$transfer]]),
            'api.stripe.com/v1/transfers' => Http::sequence()->push(['error' => ['code' => 'balance_insufficient']], 400)->push($transfer),
        ]);

        $this->assertSame('pending', $gateway->withdraw($operation, 'acct_translator', 450));
        $this->assertSame('paid', $gateway->withdraw($operation, 'acct_translator', 450));
        $this->travel(25)->hours();
        $this->assertSame('paid', $gateway->withdraw($operation, 'acct_translator', 450));
        $requests = Http::recorded(fn ($request) => $request->method() === 'POST');
        $this->assertCount(2, $requests);
        foreach ($requests as [$request]) {
            $this->assertTrue($request->hasHeader('Idempotency-Key', $group));
        }
    }

    private function stripeCashEvent(array $event): TestResponse
    {
        $body = json_encode($event + ['object' => 'event', 'livemode' => false], JSON_THROW_ON_ERROR);
        $time = time();
        $signature = hash_hmac('sha256', $time.'.'.$body, 'whsec_cash_test');

        return $this->call('POST', route('cash.webhook'), server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => "t={$time},v1={$signature}",
        ], content: $body);
    }

    public function test_currency_name_is_used_in_the_wallet_and_quote(): void
    {
        $this->gateway();
        config(['cash.name' => 'Moedas da Comunidade']);
        $this->actingAs(User::factory()->create())->get(route('cash.index'))
            ->assertOk()->assertSeeText('Carteira Moedas da Comunidade');
        $this->post(route('cash.quote'), ['kind' => 'topup', 'amount' => '5,00'])
            ->assertOk()->assertSeeText('4,20 Moedas da Comunidade');
    }

    public function test_admin_report_distinguishes_reversals_from_withdrawals_and_keeps_accounts_separate(): void
    {
        $this->gateway();
        $member = User::factory()->create(['name' => 'Apoiador visível']);
        $topup = $this->topUp($member);
        $this->reverse($topup, 250);
        DB::table('cash_wallets')->insert([
            'user_id' => $member->id, 'gateway' => 'other:sandbox', 'purchased' => 9500,
        ]);
        $wallet = DB::table('cash_wallets')->where('gateway', 'wallet:sandbox')->firstOrFail();
        DB::table('cash_operations')->insert([
            'id' => (string) Str::uuid(), 'cash_wallet_id' => $wallet->id, 'gateway' => $wallet->gateway,
            'kind' => 'withdrawal', 'status' => 'pending', 'units' => 125, 'recipient' => 'nao_exibir_id_do_recebedor',
            'created_at' => now(),
        ]);
        $route = route('admin.cash.report');
        $this->get($route)->assertRedirect('/');
        $this->actingAs(User::factory()->create(['admin_level' => 1]));
        $this->get($route)->assertOk()->assertSeeText('Apoiador visível')->assertSeeText('Revertido: R$ 2,50')
            ->assertSeeText('2,10 Cash')->assertSeeText('1,25 Cash')->assertDontSeeText('95,00 Cash')
            ->assertDontSee('nao_exibir_id_do_recebedor')->assertDontSee('txn-'.$topup);
        $this->get(route('admin.cash.report', ['account' => 'other:sandbox']))->assertOk()
            ->assertSeeText('95,00 Cash')->assertDontSeeText('Revertido: R$ 2,50');
        $this->get(route('admin.cash.report', ['kind' => 'withdrawal', 'status' => 'pending']))->assertOk()
            ->assertSeeText('1,25 Cash')->assertDontSeeText('Revertido: R$ 2,50');
    }

    public function test_admin_report_marks_scheduled_runs_but_not_manually_invoked_commands(): void
    {
        $report = route('admin.cash.report');
        $this->actingAs(User::factory()->create(['admin_level' => 1]));
        $this->artisan('cash:reconcile-withdrawals')->assertSuccessful();
        $this->get($report)->assertOk()->assertSeeText('Sem execução registrada');

        $events = collect(app(Schedule::class)->events());
        $withdrawals = $events->first(fn ($event) => str_contains($event->command, 'cash:reconcile-withdrawals'));
        $expire = $events->first(fn ($event) => str_contains($event->command, 'bounties:expire'));
        $withdrawals->finish($this->app, 0);
        $expire->finish($this->app, 1);
        $this->get($report)->assertOk()->assertSeeText('Execução concluída')->assertSeeText('Última execução falhou');

        $this->travel(11)->minutes();
        $this->get($report)->assertOk()->assertSeeText('Sem execução recente');
    }

    public function test_reversed_topup_blocks_approval_until_a_reservation_returns_to_the_correct_wallet(): void
    {
        $this->gateway();
        $owner = User::factory()->create();
        $topup = $this->topUp($owner);
        $bounty = $this->bounty($owner);
        $this->post(route('cash.reserve', $bounty), ['attempt' => (string) Str::uuid(), 'amount' => '3,00'])->assertRedirect();
        $submission = $this->submit($bounty, User::factory()->create());

        $this->reverse($topup, 250);
        $this->assertSame(0, $this->balance($owner, 'purchased'));
        $this->assertSame(90, $this->balance($owner, 'reversal_debt'));
        $this->reverse($topup, 250);
        $this->reverse($topup, 100);
        $this->assertSame(90, $this->balance($owner, 'reversal_debt'));
        $this->reverse($topup, 500);
        $this->assertSame(300, $this->balance($owner, 'reversal_debt'));

        $this->actingAs($owner)->get(route('cash.index'))->assertOk()
            ->assertSeeText('Pendência de recarga: 3,00 Cash')
            ->assertSeeText('Recarga revertida pelo provedor');
        $this->post(route('cash.reserve', $bounty), ['attempt' => (string) Str::uuid(), 'amount' => '1,00'])->assertConflict();
        $this->post(route('cash.quote'), ['kind' => 'withdrawal', 'amount' => '1,00'])->assertConflict();
        $this->actingAs(User::factory()->create(['admin_level' => 1]))
            ->post(route('admin.bounties.decide', $submission), ['decision' => 'approved', 'reason' => 'Aprovada.'])->assertConflict();
        $this->assertDatabaseCount('comics', 0);

        $this->travel(2)->days();
        $this->get(route('bounties.show', $bounty))->assertOk()->assertSeeText('Expirado');
        $this->assertSame(0, $this->balance($owner, 'reversal_debt'));
        $this->assertSame(0, $this->balance($owner, 'reserved'));
        $this->assertSame(0, $this->balance($owner, 'purchased'));
        $this->assertSame(2, DB::table('cash_operations')->where('kind', 'topup_reversal')->count());
    }

    public function test_first_confirmation_can_already_include_a_partial_reversal(): void
    {
        $this->gateway();
        $user = User::factory()->create();
        $quote = $this->actingAs($user)->post(route('cash.quote'), ['kind' => 'topup', 'amount' => '5,00'])
            ->assertOk()->viewData('operation');
        $this->post(route('cash.execute', $quote->id))->assertRedirect();
        $this->reverse($quote->id, 250);
        $this->assertSame(210, $this->balance($user, 'purchased'));
        $this->assertSame(0, $this->balance($user, 'reversal_debt'));
        $this->reverse($quote->id, 250);
        $this->assertSame(210, $this->balance($user, 'purchased'));
        $this->assertSame(1, DB::table('cash_operations')->where('kind', 'topup_reversal')->count());
    }

    public function test_confirmed_topups_fund_repeated_reservations_that_return_once_to_each_sponsor(): void
    {
        $gateway = $this->gateway();
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $this->actingAs($owner)->post(route('cash.quote'), ['kind' => 'topup', 'amount' => '4,99'])->assertUnprocessable();
        $this->topUp($owner);
        $this->topUp($other);
        $bounty = $this->bounty($owner);
        $first = ['attempt' => (string) Str::uuid(), 'amount' => '1,25'];
        $url = route('cash.reserve', $bounty);
        $this->actingAs($owner)->post($url, $first)->assertRedirect();
        $this->post($url, $first)->assertRedirect();
        $this->post($url, ['attempt' => (string) Str::uuid(), 'amount' => '0,75'])->assertRedirect();
        $this->actingAs($other)->post($url, ['attempt' => (string) Str::uuid(), 'amount' => '2,00'])->assertRedirect();
        $this->assertSame(400, $bounty->fresh()->reward_cash_units);
        $this->assertSame(220, $this->balance($owner, 'purchased'));
        $this->assertSame(200, $this->balance($other, 'reserved'));
        $submission = $this->submit($bounty, User::factory()->create());
        $this->travel(2)->days();
        $this->actingAs(User::factory()->create(['admin_level' => 1]))
            ->post(route('admin.bounties.decide', $submission), ['decision' => 'approved', 'reason' => 'Aprovada.'])->assertConflict();
        $this->actingAs($other)->get(route('cash.index'))->assertOk()->assertSeeText('Reserva devolvida automaticamente');
        $this->artisan('bounties:expire')->assertSuccessful();
        $this->assertSame('expired', $bounty->fresh()->status);
        foreach ([$owner, $other] as $user) {
            $this->assertSame(420, $this->balance($user, 'purchased'));
            $this->assertSame(0, $this->balance($user, 'reserved'));
            $this->actingAs($user)->get(route('cash.index'))->assertOk()->assertSeeText('Reserva devolvida automaticamente');
        }
    }

    public function test_only_earned_cash_can_be_withdrawn_and_a_pending_or_failed_withdrawal_is_reconciled_once(): void
    {
        $gateway = $this->gateway();
        $owner = User::factory()->create();
        $translator = User::factory()->create();
        $admin = User::factory()->create(['admin_level' => 1]);
        $this->topUp($owner);
        $this->post(route('cash.quote'), ['kind' => 'withdrawal', 'amount' => '2,00'])->assertUnprocessable();
        $bounty = $this->bounty($owner);
        $this->post(route('cash.reserve', $bounty), ['attempt' => (string) Str::uuid(), 'amount' => '4,00'])->assertRedirect();
        $submission = $this->submit($bounty, $translator);
        try {
            $decision = route('admin.bounties.decide', $submission);
            $this->actingAs($admin)->post($decision, ['decision' => 'approved', 'reason' => 'Aprovada.'])->assertRedirect();
            $this->post($decision, ['decision' => 'approved', 'reason' => 'Aprovada.'])->assertRedirect();
            $this->assertSame(0, $this->balance($owner, 'reserved'));
            $this->assertSame(400, $this->balance($translator, 'earned'));
            $quote = $this->actingAs($translator)->post(route('cash.quote'), ['kind' => 'withdrawal', 'amount' => '4,00'])
                ->assertOk()->assertSeeText('R$ 3,40')->viewData('operation');
            $gateway->shouldReceive('withdraw')->times(3)->with($quote->id, 'verified', 340)
                ->andReturn('pending', 'pending', 'failed');
            $execute = route('cash.execute', $quote->id);
            $this->post($execute)->assertRedirect(route('cash.index'));
            $this->assertSame(400, $this->balance($translator, 'withdrawing'));
            $this->assertSame(0, $this->balance($translator, 'earned'));
            $this->post(route('cash.quote'), ['kind' => 'withdrawal', 'amount' => '4,00'])->assertUnprocessable();
            $this->actingAs($owner)->post($execute)->assertNotFound();
            $this->artisan('cash:reconcile-withdrawals')->expectsOutput('0 saque(s) com resultado definitivo registrado.')->assertSuccessful();
            $this->travel(5)->minutes();
            $this->artisan('cash:reconcile-withdrawals')->expectsOutput('0 saque(s) com resultado definitivo registrado.')->assertSuccessful();
            $this->assertSame(400, $this->balance($translator, 'withdrawing'));
            $this->travel(5)->minutes();
            $manual = route('admin.cash.reconcile-withdrawals');
            $this->actingAs($translator)->post($manual)->assertRedirect('/');
            $this->actingAs($admin)->post($manual)->assertRedirect()
                ->assertSessionHas('success', '1 saque(s) com resultado definitivo registrado. Saques sem confirmação permanecem reservados.');
            $this->artisan('cash:reconcile-withdrawals')->expectsOutput('0 saque(s) com resultado definitivo registrado.')->assertSuccessful();
            $this->assertSame(400, $this->balance($translator, 'earned'));
            $this->assertSame(0, $this->balance($translator, 'withdrawing'));
            $this->actingAs($translator);
            $retry = $this->post(route('cash.quote'), ['kind' => 'withdrawal', 'amount' => '4,00'])->assertOk()->viewData('operation');
            $gateway->shouldReceive('withdraw')->once()->with($retry->id, 'verified', 340)->andReturn('paid');
            $this->post(route('cash.execute', $retry->id))->assertRedirect();
            $this->post(route('cash.execute', $retry->id))->assertRedirect();
            $this->assertSame(0, $this->balance($translator, 'earned'));
            $this->assertSame(0, $this->balance($translator, 'withdrawing'));
            $this->get(route('cash.index'))->assertOk()->assertSeeText('Saque pago');
        } finally {
            foreach (Comic::query()->with('pages')->get() as $comic) {
                foreach ($comic->pages as $page) {
                    ImageStore::delete($page->image_path);
                }
            }
        }
    }

    private function rates(): array
    {
        return [
            'cents_per_cash' => 100, 'provider_topup_bps' => 400, 'provider_topup_fixed' => 10,
            'site_topup_bps' => 0, 'site_topup_fixed' => 20,
            'provider_withdrawal_bps' => 1000, 'provider_withdrawal_fixed' => 0,
            'site_withdrawal_bps' => 500, 'site_withdrawal_fixed' => 0,
        ];
    }

    private function gateway(): MockInterface
    {
        $gateway = \Mockery::mock(CashWalletGateway::class);
        $gateway->shouldReceive('identifier')->andReturn('wallet:sandbox');
        $gateway->shouldReceive('livemode')->andReturnFalse();
        $gateway->shouldReceive('verifiedRecipient')->andReturn('verified');
        $gateway->shouldReceive('checkout')->andReturn('https://gateway.example/checkout');
        $gateway->shouldReceive('confirmedTopUp')->andReturnUsing(function ($request) {
            abort_unless($request->header('X-Test-Signature') === 'valid', 403);

            return $request->all();
        });
        $this->app->instance(CashWalletGateway::class, $gateway);
        $this->actingAs(User::factory()->create(['admin_level' => 1]))->post(route('admin.cash.update'), $this->rates())->assertRedirect();

        return $gateway;
    }

    private function topUp(User $user): string
    {
        $quote = $this->actingAs($user)->post(route('cash.quote'), ['kind' => 'topup', 'amount' => '5,00'])
            ->assertOk()->assertSeeText('R$ 0,30')->assertSeeText('R$ 0,50')->assertSeeText('4,20 Cash')->viewData('operation');
        $this->post(route('cash.execute', $quote->id))->assertRedirect('https://gateway.example/checkout');
        $data = ['operation' => $quote->id, 'reference' => 'txn-'.$quote->id, 'currency' => 'BRL', 'amount_cents' => 500];
        $this->postJson(route('cash.webhook'), $data)->assertForbidden();
        $this->postJson(route('cash.webhook'), [...$data, 'amount_cents' => 499], ['X-Test-Signature' => 'valid'])->assertConflict();
        $this->postJson(route('cash.webhook'), $data, ['X-Test-Signature' => 'valid'])->assertNoContent();
        $this->postJson(route('cash.webhook'), $data, ['X-Test-Signature' => 'valid'])->assertNoContent();
        $this->assertSame(420, $this->balance($user, 'purchased'));

        return $quote->id;
    }

    private function reverse(string $id, int $cents): void
    {
        $this->postJson(route('cash.webhook'), [
            'operation' => $id, 'reference' => 'txn-'.$id, 'currency' => 'BRL', 'amount_cents' => 500,
            'reversed_cents' => $cents,
        ], ['X-Test-Signature' => 'valid'])->assertNoContent();
    }

    private function bounty(User $owner): TranslationBounty
    {
        $this->actingAs($owner)->post(route('bounties.store'), [
            'title' => 'Original', 'source' => 'other', 'source_url' => 'https://example.org/original',
            'source_language' => 'JA', 'target_language' => 'PT-BR', 'scope' => 'Completa',
            'deadline' => now()->addDay()->format('Y-m-d H:i:s'), 'reward_type' => 'cash',
        ])->assertRedirect();

        return TranslationBounty::query()->sole();
    }

    private function submit(TranslationBounty $bounty, User $translator): BountySubmission
    {
        $response = $this->actingAs($translator)->post(route('bounties.submissions.store', $bounty), [
            'title' => 'Tradução', 'expected_pages' => 1, 'images' => [UploadedFile::fake()->image('pag.png')],
        ])->assertOk();
        $submission = BountySubmission::query()->findOrFail($response->json('comic_id'));
        $this->postJson(route('bounties.submissions.finish', $submission))->assertOk();

        return $submission;
    }

    private function balance(User $user, string $field): int
    {
        return (int) DB::table('cash_wallets')->where('user_id', $user->id)->value($field);
    }
}
