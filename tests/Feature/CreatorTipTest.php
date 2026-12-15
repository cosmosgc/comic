<?php

namespace Tests\Feature;

use App\Models\Comic;
use App\Models\ForumBan;
use App\Models\PremiumSetting;
use App\Models\User;
use App\Services\StripeConnect;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class CreatorTipTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'services.stripe.enabled' => true,
            'stripe_connect.paused' => false,
            'stripe_connect.enabled' => true,
            'stripe_connect.secret' => 'sk_test_example',
            'stripe_connect.livemode' => false,
            'stripe_connect.connected_webhook_secret' => 'whsec_connected',
            'stripe_connect.platform_webhook_secret' => 'whsec_platform',
            'stripe_connect.commission_bps' => 1000,
            'stripe_connect.estimated_fee_bps' => 399,
            'stripe_connect.estimated_fee_fixed_cents' => 39,
        ]);
        $this->artisan('migrate');
        Http::preventStrayRequests();
    }

    public function test_creator_confirms_eligibility_and_resumes_the_same_stripe_account(): void
    {
        $creator = User::factory()->create();
        $form = route('tips.onboarding');
        Http::fake([
            'api.stripe.com/v2/core/accounts' => Http::response(['id' => 'acct_creator']),
            'api.stripe.com/v2/core/account_links' => Http::response(['url' => 'https://connect.stripe.com/setup/test']),
            'api.stripe.com/v1/account' => Http::response($this->readyAccount()),
        ]);

        $this->post($form, ['eligible' => 1])->assertRedirect(route('login'));
        $this->actingAs($creator)->post($form)->assertInvalid(['eligible']);
        $this->post($form, ['eligible' => 1])->assertRedirect('https://connect.stripe.com/setup/test');
        $this->post($form, ['eligible' => 1])->assertRedirect('https://connect.stripe.com/setup/test');
        $this->get(route('tips.onboarding.return'))->assertRedirect(route('member.monetization'));
        $this->assertDatabaseHas('creator_tip_accounts', ['user_id' => $creator->id, 'stripe_account_id' => 'acct_creator', 'ready' => true]);

        $this->assertCount(1, Http::recorded(fn (ClientRequest $request) => str_ends_with($request->url(), '/v2/core/accounts')));
        Http::assertSent(fn (ClientRequest $request) => str_ends_with($request->url(), '/v2/core/accounts')
            && $request['dashboard'] === 'full' && $request['identity']['country'] === 'br'
            && $request['defaults']['responsibilities'] === ['fees_collector' => 'stripe', 'losses_collector' => 'stripe']
            && $request->hasHeader('Idempotency-Key'));
        $this->get(route('member.monetization'))->assertOk()->assertSee('Recebimento ativo.');
    }

    public function test_admin_can_configure_tip_amounts_and_fees_without_exposing_credentials(): void
    {
        $admin = User::factory()->create(['admin_level' => 1]);
        $index = route('admin.creator-tips.index');
        $update = route('admin.creator-tips.update');
        $settings = [
            'enabled' => '1', 'environment' => 'sandbox', 'amounts' => ['6,00', '12,00', '24,00'],
            'commission' => '12,50', 'estimated_fee_percent' => '3,99', 'estimated_fee_fixed' => '0,39',
        ];

        $this->post($update, $settings)->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->post($update, $settings)->assertRedirect('/');
        $this->actingAs($admin)->get($index)->assertOk()
            ->assertSee('Configurações de gorjetas')->assertDontSee('sk_test_example')->assertDontSee('whsec_connected');
        $this->post($update, [...$settings, 'amounts' => ['6', '6,00', '24']])->assertInvalid(['amounts']);
        $this->post($update, [...$settings, 'secret' => 'nao-salvar'])->assertRedirect($index);

        config(['stripe_connect.commission_bps' => 1000, 'stripe_connect.amounts' => StripeConnect::AMOUNTS]);
        PremiumSetting::applyToConfig();
        $this->assertSame([600, 1200, 2400], app(StripeConnect::class)->amounts());
        $this->assertSame(150, app(StripeConnect::class)->quote(1200)['commission']);
        $this->assertStringNotContainsString('nao-salvar', PremiumSetting::query()->findOrFail('stripe_connect_settings')->value);

        $creator = User::factory()->create();
        $this->account($creator);
        $this->get(route('tips.show', $creator))->assertOk()->assertSee('R$ 12,00')->assertDontSee('R$ 10,00');
        $this->post(route('tips.store', $creator), [
            'amount' => 1000, 'commission' => 100, 'estimated_fee' => 79, 'attempt' => (string) Str::uuid(),
        ])->assertInvalid(['amount']);
    }

    #[TestWith(['services.stripe.enabled', false])]
    #[TestWith(['stripe_connect.paused', true])]
    public function test_disabled_tip_offers_block_new_payments_and_onboarding(string $setting, bool $value): void
    {
        config([$setting => $value]);
        $creator = User::factory()->create();
        $this->account($creator);
        $this->actingAs(User::factory()->create());

        $this->get(route('tips.show', $creator))->assertNotFound();
        $this->post(route('tips.store', $creator), [
            'amount' => 1000, 'commission' => 100, 'estimated_fee' => 79, 'attempt' => (string) Str::uuid(),
        ])->assertNotFound();
        $this->post(route('tips.onboarding'), ['eligible' => 1])->assertNotFound();
        $this->get(route('member.monetization'))->assertOk()->assertSeeText('Relatório mensal de gorjetas');

        $this->assertDatabaseCount('creator_tips', 0);
        $this->assertDatabaseCount('creator_tip_accounts', 1);
        Http::assertNothingSent();
    }

    public function test_admin_must_confirm_live_activation_and_configure_the_live_credentials(): void
    {
        $settings = [
            'enabled' => '1', 'environment' => 'live', 'amounts' => ['5', '10', '25'],
            'commission' => '10', 'estimated_fee_percent' => '3,99', 'estimated_fee_fixed' => '0,39',
        ];
        $url = route('admin.creator-tips.update');
        $admin = User::factory()->create(['admin_level' => 1]);
        $this->actingAs($admin);
        $this->post($url, [...$settings, 'confirm_live' => '1'])->assertInvalid(['environment']);
        config([
            'stripe_connect.live.secret' => 'sk_live_example',
            'stripe_connect.live.connected_webhook_secret' => 'whsec_live_connected',
            'stripe_connect.live.platform_webhook_secret' => 'whsec_live_platform',
        ]);
        $this->post($url, $settings)->assertInvalid(['confirm_live']);
        $this->assertDatabaseMissing('premium_settings', ['key' => 'stripe_connect_settings']);
        $this->post($url, [...$settings, 'confirm_live' => '1'])->assertInvalid(['fiscal_note']);
        $this->assertDatabaseCount('creator_tip_audit_entries', 0);
        $note = 'Revisão interna preliminar. Consulta municipal pendente.';
        $this->post($url, [...$settings, 'confirm_live' => '1', 'fiscal_note' => $note])
            ->assertRedirect(route('admin.creator-tips.index'));
        $this->assertDatabaseHas('creator_tip_audit_entries', [
            'actor_id' => $admin->id, 'confirmed_by_operator' => true, 'note' => $note,
        ]);
        $this->get(route('admin.creator-tips.index'))->assertOk()->assertSee($note);
        $this->assertTrue(app(StripeConnect::class)->livemode());
        $this->assertSame('whsec_live_connected', app(StripeConnect::class)->webhookSecret(true));
    }

    public function test_admin_export_separates_environments_and_carries_confirmed_amounts_and_reversals(): void
    {
        foreach ([['ch_live', true, '2026-12-10 20:10:00'], ['ch_sandbox', false, '2026-12-10 20:10:00'],
            ['ch_previous', true, '2026-11-30 23:59:59'], ['ch_unpaid', true, null]] as [$charge, $livemode, $paidAt]) {
            DB::table('creator_tips')->insert([
                'id' => (string) Str::uuid(), 'livemode' => $livemode, 'stripe_account_id' => 'acct_creator',
                'stripe_charge_id' => $charge, 'amount_cents' => 500, 'quoted_commission_cents' => 50,
                'commission_cents' => 50, 'stripe_fee_cents' => 59, 'creator_net_cents' => 391,
                'refunded_cents' => 200, 'commission_refunded_cents' => 20, 'paid_at' => $paidAt,
            ]);
        }

        $url = route('admin.creator-tips.export', ['environment' => 'live', 'month' => '2026-12']);
        $this->actingAs(User::factory()->create())->get($url)->assertRedirect('/');
        $response = $this->actingAs(User::factory()->create(['admin_level' => 1]))->get($url)
            ->assertOk()->assertDownload('gorjetas-live-2026-12.csv');
        $lines = explode("\n", trim($response->streamedContent()));
        $this->assertCount(2, $lines);
        $row = str_getcsv($lines[1], ';', '"', '');
        $this->assertSame('ch_live', $row[4]);
        $this->assertSame(['500', '50', '59', '391', '200', '20'], array_slice($row, 6, 6));
    }

    public function test_tip_checkout_uses_creator_account_and_retries_the_same_attempt(): void
    {
        $creator = User::factory()->create();
        $payer = User::factory()->create();
        $this->account($creator);
        $id = (string) Str::uuid();
        $url = route('tips.store', $creator);
        $data = ['attempt' => $id, 'amount' => 1000, 'commission' => 100, 'estimated_fee' => 79];
        Http::fake([
            'api.stripe.com/v1/account' => Http::response($this->readyAccount()),
            'api.stripe.com/v1/checkout/sessions' => Http::response([
                'id' => 'cs_test_tip', 'url' => 'https://checkout.stripe.com/c/pay/test', 'livemode' => false,
            ]),
        ]);

        $this->actingAs($payer)->get($url)->assertOk()->assertSee('Tarifa Stripe estimada: R$ 0,79');
        $this->post($url, [...$data, 'commission' => 1])->assertConflict();
        $this->post($url, $data)->assertRedirect('https://checkout.stripe.com/c/pay/test');
        $this->post($url, $data)->assertRedirect('https://checkout.stripe.com/c/pay/test');
        $this->assertDatabaseCount('creator_tips', 1);
        $this->assertDatabaseHas('creator_tips', ['id' => $id, 'stripe_session_id' => 'cs_test_tip', 'paid_at' => null]);
        Http::assertSent(function (ClientRequest $request) use ($id): bool {
            parse_str($request->body(), $fields);

            return $request->hasHeader('Stripe-Account', 'acct_creator')
                && $request->hasHeader('Idempotency-Key', 'tip-'.$id)
                && data_get($fields, 'payment_intent_data.application_fee_amount') === '100'
                && data_get($fields, 'payment_intent_data.metadata.creator_tip_id') === $id
                && data_get($fields, 'line_items.0.price_data.currency') === 'brl';
        });

        $this->get(route('tips.status', $id))->assertOk()->assertSee('Aguardando confirmação');
        $this->actingAs($creator)->get(route('tips.status', $id))->assertNotFound();
        $this->post($url, $data)->assertForbidden();
        ForumBan::query()->create(['user_id' => $creator->id]);
        $this->actingAs($payer)->post($url, $data)->assertConflict();
        config(['stripe_connect.livemode' => true]);
        $this->get($url)->assertNotFound();
    }

    public function test_comic_reader_links_tips_to_the_uploader_when_eligible(): void
    {
        $uploader = User::factory()->create();
        $comic = Comic::factory()->create(['user_id' => $uploader->id, 'author' => 'Outro autor']);
        $reader = User::factory()->create();
        $slug = route('comics.showBySlug', $comic->slug);
        $byId = route('comics.showById', $comic->id);
        $label = 'Enviar gorjeta para quem publicou';
        $tipUrl = route('tips.show', $uploader);

        $this->get($slug)->assertOk()->assertSee($label)
            ->assertSee('Quem publicou ainda não tem o recebimento de gorjetas ativo.')
            ->assertSee('id="uploader-tip-status"', false)->assertDontSee($tipUrl);
        $this->account($uploader);
        $this->get($slug)->assertOk()->assertSee($label)->assertSee($tipUrl)
            ->assertDontSee('id="uploader-tip-status"', false);
        $this->get($tipUrl)->assertOk()->assertSee('Você pode enviar como visitante.');
        $this->actingAs($reader);
        $this->get($slug)->assertOk()->assertSee($label)->assertSee($tipUrl);
        $this->get($byId)->assertOk()->assertSee($label)->assertSee($tipUrl);
        $this->actingAs($uploader)->get($slug)->assertOk()->assertSee($label)
            ->assertSee('Configurar recebimento no Meu painel')->assertDontSee($tipUrl);
    }

    public function test_guest_can_retry_checkout_and_read_only_a_valid_private_receipt(): void
    {
        $creator = User::factory()->create();
        $this->account($creator);
        $id = (string) Str::uuid();
        $url = route('tips.store', $creator);
        $data = ['attempt' => $id, 'amount' => 1000, 'commission' => 100, 'estimated_fee' => 79, 'guest_name' => 'Leitor'];
        Http::fake([
            'api.stripe.com/v1/account' => Http::response($this->readyAccount()),
            'api.stripe.com/v1/checkout/sessions' => Http::response([
                'id' => 'cs_test_guest', 'url' => 'https://checkout.stripe.com/c/pay/guest', 'livemode' => false,
            ]),
        ]);

        $this->post($url, [...$data, 'guest_name' => str_repeat('x', 81)])->assertInvalid(['guest_name']);
        $this->withSession(['_token' => 'first-session'])->post($url, $data)->assertRedirect('https://checkout.stripe.com/c/pay/guest');
        $this->post($url, $data)->assertRedirect('https://checkout.stripe.com/c/pay/guest');
        $this->withSession(['_token' => 'other-session'])->post($url, $data)->assertConflict();
        $this->assertDatabaseCount('creator_tips', 1);
        $this->assertDatabaseHas('creator_tips', [
            'id' => $id, 'payer_id' => null, 'guest_name' => 'Leitor', 'stripe_session_id' => 'cs_test_guest',
        ]);

        $requests = Http::recorded(fn (ClientRequest $request) => str_ends_with($request->url(), '/v1/checkout/sessions'))->values();
        $this->assertCount(2, $requests);
        parse_str($requests[0][0]->body(), $fields);
        $receipt = $fields['success_url'];
        $this->assertSame($requests[0][0]->body(), $requests[1][0]->body());
        $this->get(route('tips.guest-receipt', $id))->assertForbidden();
        $this->get($receipt.'&extra=1')->assertForbidden();
        $this->get($receipt)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('Aguardando confirmação')->assertDontSee('url: window.location.href', false);
        DB::table('creator_tips')->where('id', $id)->update(['paid_at' => now()]);
        $this->get($receipt)->assertOk()->assertSee('Pagamento confirmado');
        $this->travel(31)->days();
        $this->get($receipt)->assertForbidden();
    }

    public function test_guest_can_review_and_pay_a_custom_tip_in_reais(): void
    {
        $creator = User::factory()->create();
        $this->account($creator);
        $show = route('tips.show', $creator);
        $store = route('tips.store', $creator);
        $this->get($show)->assertOk()->assertSee('Escolher outro valor');
        $this->get($show.'?custom_amount=17,50')->assertOk()
            ->assertSee('Continuar para pagar R$ 17,50')->assertSee('Comissão do site: R$ 1,75')
            ->assertSee('Tarifa Stripe estimada: R$ 1,09');
        $this->get($show.'?custom_amount=17.50')->assertOk()->assertSee('Continuar para pagar R$ 17,50');

        $data = ['attempt' => (string) Str::uuid(), 'custom_amount' => '17,50', 'commission' => 175, 'estimated_fee' => 109];
        foreach (['4,99', '500,01'] as $invalidAmount) {
            $this->post($store, [...$data, 'custom_amount' => $invalidAmount])->assertInvalid(['custom_amount']);
        }
        foreach (['20,001', '1e2'] as $invalidAmount) {
            $this->get($show.'?custom_amount='.$invalidAmount)->assertInvalid(['custom_amount']);
        }
        $this->post($store, [...$data, 'amount' => 500])->assertInvalid(['amount']);
        $this->post($store, [...$data, 'commission' => 1])->assertConflict();
        $this->assertDatabaseCount('creator_tips', 0);

        Http::fake([
            'api.stripe.com/v1/account' => Http::response($this->readyAccount()),
            'api.stripe.com/v1/checkout/sessions' => Http::response([
                'id' => 'cs_test_custom', 'url' => 'https://checkout.stripe.com/c/pay/custom', 'livemode' => false,
            ]),
        ]);
        $this->post($store, $data)->assertRedirect('https://checkout.stripe.com/c/pay/custom');
        $this->assertDatabaseHas('creator_tips', [
            'id' => $data['attempt'], 'amount_cents' => 1750, 'quoted_commission_cents' => 175, 'payer_id' => null,
        ]);
        Http::assertSent(function (ClientRequest $request): bool {
            parse_str($request->body(), $fields);

            return $request->hasHeader('Stripe-Account', 'acct_creator')
                && data_get($fields, 'line_items.0.price_data.unit_amount') === '1750'
                && data_get($fields, 'payment_intent_data.application_fee_amount') === '175';
        });
    }

    public function test_reports_scope_confirmed_tips_by_creator_environment_and_month(): void
    {
        $creator = User::factory()->create(['name' => 'ContaCriadora']);
        $payer = User::factory()->create(['name' => 'ContaPagadora']);
        $otherCreator = User::factory()->create(['name' => 'OutraContaCriadora']);
        foreach ([
            [$creator->id, false, '2026-12-01 00:00:00', null, $payer->id],
            [$creator->id, false, '2026-12-31 23:59:59', 'NomeVisitante', null],
            [$creator->id, false, '2026-12-31 23:59:59', null, null],
            [$otherCreator->id, false, '2026-12-10 12:00:00', 'GorjetaDeOutroCriador', null],
            [$creator->id, true, '2026-12-10 12:00:00', 'GorjetaDeProducao', null],
            [$creator->id, false, '2027-01-01 00:00:00', 'GorjetaDeJaneiro', null],
            [$creator->id, false, null, 'PagamentoPendente', null],
        ] as [$creatorId, $live, $paidAt, $guestName, $payerId]) {
            DB::table('creator_tips')->insert([
                'id' => (string) Str::uuid(), 'creator_id' => $creatorId, 'livemode' => $live,
                'payer_id' => $payerId, 'guest_name' => $guestName,
                'guest_checkout_hash' => $payerId === null ? str_repeat('a', 64) : null,
                'stripe_account_id' => 'acct_creator', 'amount_cents' => 500, 'quoted_commission_cents' => 50,
                'commission_cents' => 50, 'stripe_fee_cents' => 59, 'creator_net_cents' => 391,
                'refunded_cents' => 200, 'commission_refunded_cents' => 20, 'paid_at' => $paidAt,
            ]);
        }

        $filters = ['environment' => 'sandbox', 'month' => '2026-12'];
        $memberReport = route('member.monetization', $filters);
        $adminReport = route('admin.creator-tips.report', $filters);
        $this->get($memberReport)->assertRedirect(route('login'));
        $this->get($adminReport)->assertRedirect(route('login'));
        config(['stripe_connect.enabled' => false]);
        $this->actingAs($creator)->get($memberReport)->assertOk()
            ->assertSeeText('ContaPagadora')->assertSeeText('NomeVisitante')->assertSeeText('Visitante')
            ->assertSeeText('R$ 15,00')->assertSeeText('R$ 11,73')
            ->assertDontSee('GorjetaDeOutroCriador')->assertDontSee('GorjetaDeProducao')
            ->assertDontSee('GorjetaDeJaneiro')->assertDontSee('PagamentoPendente')->assertDontSee($payer->email);
        $this->get($adminReport)->assertRedirect('/');
        $this->actingAs(User::factory()->create(['admin_level' => 1]))->get($adminReport)->assertOk()
            ->assertSeeText('OutraContaCriadora')->assertSeeText('GorjetaDeOutroCriador')->assertSeeText('R$ 20,00')
            ->assertDontSee('GorjetaDeProducao');
        $this->get(route('admin.creator-tips.report', [...$filters, 'environment' => 'live']))->assertOk()
            ->assertSeeText('GorjetaDeProducao')->assertDontSee('NomeVisitante');
    }

    public function test_webhook_records_effective_amounts_and_reverses_commission_only_on_refund_or_final_loss(): void
    {
        $creator = User::factory()->create();
        $payer = User::factory()->create();
        $this->account($creator);
        $id = (string) Str::uuid();
        DB::table('creator_tips')->insert([
            'id' => $id, 'creator_id' => $creator->id, 'payer_id' => $payer->id,
            'livemode' => false, 'stripe_account_id' => 'acct_creator', 'stripe_session_id' => 'cs_test_tip',
            'amount_cents' => 1000, 'quoted_commission_cents' => 100, 'created_at' => now(),
        ]);
        $refunds = [];
        $disputes = [];
        $commissionRefunded = 0;
        Http::fake(function (ClientRequest $request) use ($id, &$refunds, &$disputes, &$commissionRefunded) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($request->method() === 'POST' && $path === '/v1/application_fees/fee_tip/refunds') {
                $amount = (int) $request['amount'];
                $commissionRefunded += $amount;

                return Http::response(['fee' => 'fee_tip', 'amount' => $amount]);
            }

            return Http::response(match ($path) {
                '/v1/payment_intents/pi_tip' => [
                    'id' => 'pi_tip', 'metadata' => ['creator_tip_id' => $id], 'status' => 'succeeded',
                    'livemode' => false, 'currency' => 'brl', 'amount_received' => 1000, 'application_fee_amount' => 100,
                    'latest_charge' => [
                        'id' => 'ch_tip', 'paid' => true, 'amount' => 1000, 'created' => time(), 'disputed' => $disputes !== [],
                        'balance_transaction' => ['currency' => 'brl', 'net' => 821, 'fee_details' => [
                            ['type' => 'stripe_fee', 'amount' => 79], ['type' => 'application_fee', 'amount' => 100],
                        ]],
                    ],
                ],
                '/v1/checkout/sessions/cs_test_tip' => ['id' => 'cs_test_tip', 'payment_intent' => 'pi_tip', 'client_reference_id' => $id, 'payment_status' => 'paid'],
                '/v1/refunds' => ['data' => $refunds],
                '/v1/disputes' => ['data' => $disputes],
                '/v1/application_fees' => ['data' => [[
                    'id' => 'fee_tip', 'account' => 'acct_creator', 'charge' => 'ch_tip', 'currency' => 'brl',
                    'livemode' => false, 'amount' => 100, 'amount_refunded' => $commissionRefunded,
                ]]],
            });
        });

        $this->event('evt_paid', 'payment_intent.succeeded', ['id' => 'pi_tip'])->assertNoContent();
        $this->assertDatabaseHas('creator_tips', [
            'id' => $id, 'commission_cents' => 100, 'stripe_fee_cents' => 79, 'creator_net_cents' => 821,
        ]);
        $this->actingAs($payer)->get(route('tips.status', $id))->assertOk()->assertSee('Pagamento confirmado');

        $refunds = [['status' => 'pending', 'amount' => 200], ['status' => 'succeeded', 'amount' => 300]];
        $refund = ['id' => 'ch_tip', 'payment_intent' => 'pi_tip'];
        $this->event('evt_refund', 'charge.refunded', $refund)->assertNoContent();
        $this->event('evt_refund', 'charge.refunded', $refund)->assertNoContent();
        $this->assertDatabaseHas('creator_tips', ['id' => $id, 'refunded_cents' => 300, 'commission_refunded_cents' => 30]);
        $this->assertCount(1, Http::recorded(fn (ClientRequest $request) => $request->method() === 'POST'));

        $dispute = ['id' => 'dp_tip', 'payment_intent' => 'pi_tip'];
        $disputes = [['status' => 'needs_response', 'amount' => 700]];
        $this->event('evt_dispute', 'charge.dispute.created', $dispute)->assertNoContent();
        $this->assertDatabaseHas('creator_tips', ['id' => $id, 'dispute_status' => 'em análise', 'commission_refunded_cents' => 30]);

        $disputes = [['status' => 'lost', 'amount' => 700]];
        $this->event('evt_lost', 'charge.dispute.closed', $dispute)->assertNoContent();
        $this->event('evt_dispute', 'charge.dispute.created', $dispute)->assertNoContent();
        $this->assertDatabaseHas('creator_tips', ['id' => $id, 'dispute_status' => 'perdida', 'commission_refunded_cents' => 100]);
        $this->assertCount(2, Http::recorded(fn (ClientRequest $request) => $request->method() === 'POST'));
        $this->assertDatabaseCount('stripe_connect_events', 4);
        $this->assertDatabaseCount('support_payments', 0);
    }

    private function readyAccount(): array
    {
        return [
            'id' => 'acct_creator', 'country' => 'BR', 'default_currency' => 'brl',
            'charges_enabled' => true, 'payouts_enabled' => true, 'capabilities' => ['card_payments' => 'active'],
            'controller' => ['fees' => ['payer' => 'account'], 'losses' => ['payments' => 'stripe'], 'stripe_dashboard' => ['type' => 'full']],
        ];
    }

    private function account(User $creator): void
    {
        DB::table('creator_tip_accounts')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $creator->id, 'livemode' => false,
            'stripe_account_id' => 'acct_creator', 'ready' => true, 'created_at' => now(),
        ]);
    }

    private function event(string $id, string $type, array $object): TestResponse
    {
        $body = json_encode([
            'id' => $id, 'object' => 'event', 'type' => $type, 'livemode' => false,
            'account' => 'acct_creator', 'created' => time(), 'data' => ['object' => $object],
        ], JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, 'whsec_connected');

        return $this->call('POST', route('stripe.connect.webhook'), server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
        ], content: $body);
    }
}
