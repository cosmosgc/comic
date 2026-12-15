<?php

namespace App\Services;

use App\Models\ForumBan;
use App\Models\User;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use stdClass;
use UnexpectedValueException;

class StripeConnect
{
    public const AMOUNTS = [500, 1000, 2500];

    public const MAX_TIP_CENTS = 50000;

    /** @return list<int> */
    public function amounts(): array
    {
        return config('stripe_connect.amounts', self::AMOUNTS);
    }

    public function __construct(private ?bool $mode = null) {}

    public function livemode(): bool
    {
        return $this->mode ?? config('stripe_connect.livemode');
    }

    public function webhookSecret(bool $connected): string
    {
        $key = $connected ? 'connected_webhook_secret' : 'platform_webhook_secret';

        return (string) config($this->configPrefix().$key);
    }

    public function apiConfigured(): bool
    {
        $mode = $this->livemode() ? 'live' : 'test';

        return preg_match('/\A(?:sk|rk)_'.$mode.'_/', (string) config($this->configPrefix().'secret')) === 1;
    }

    public function available(?User $viewer): bool
    {
        return ! config('stripe_connect.paused') && config('services.stripe.enabled')
            && config('stripe_connect.enabled') && $this->hasCredentials()
            && config('stripe_connect.commission_bps') >= 10 && config('stripe_connect.commission_bps') <= 3000
            && config('stripe_connect.estimated_fee_bps') >= 0 && config('stripe_connect.estimated_fee_fixed_cents') >= 0
            && ($this->livemode() || ! app()->isProduction() || ($viewer?->admin_level ?? 0) >= 1);
    }

    public function hasCredentials(): bool
    {
        return $this->apiConfigured() && filled($this->webhookSecret(true)) && filled($this->webhookSecret(false));
    }

    public function eligible(User $creator): bool
    {
        return ! ForumBan::query()->where('user_id', $creator->id)->whereNull('forum_category_id')->active()->exists();
    }

    public function accountFor(User $creator): ?stdClass
    {
        return DB::table('creator_tip_accounts')->where('user_id', $creator->id)->where('livemode', $this->livemode())->first();
    }

    public function canReceive(User $creator): bool
    {
        $account = $this->accountFor($creator);

        return $account && $account->ready && $account->enabled && ! $account->disconnected_at && $this->eligible($creator);
    }

    public function onboarding(User $creator): string
    {
        abort_unless($this->eligible($creator), 403);
        $reserved = DB::transaction(function () use ($creator): stdClass {
            User::query()->lockForUpdate()->findOrFail($creator->id);
            $reserved = $this->accountFor($creator);
            if ($reserved) {
                return $reserved;
            }

            DB::table('creator_tip_accounts')->insert([
                'id' => (string) Str::uuid(), 'user_id' => $creator->id, 'livemode' => $this->livemode(),
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return $this->accountFor($creator);
        }, 3);

        abort_if($reserved->disconnected_at, 409, 'A conta Stripe foi desconectada. Entre em contato com o suporte.');
        $accountId = $reserved->stripe_account_id;
        if ($accountId === null) {
            abort_if(now()->subHours(20)->greaterThan($reserved->created_at), 409,
                'O cadastro anterior não foi confirmado pela Stripe. Entre em contato com o suporte.');

            $account = $this->client(key: 'creator-'.$reserved->id, v2: true)->post('v2/core/accounts', [
                'dashboard' => 'full',
                'identity' => ['country' => 'br'],
                'defaults' => [
                    'currency' => 'brl',
                    'responsibilities' => ['fees_collector' => 'stripe', 'losses_collector' => 'stripe'],
                ],
                'configuration' => ['merchant' => ['capabilities' => ['card_payments' => ['requested' => true]]]],
            ])->throw()->json();

            $accountId = $this->requireId($account['id'] ?? null, 'acct');
            DB::table('creator_tip_accounts')->where('id', $reserved->id)->whereNull('stripe_account_id')
                ->update(['stripe_account_id' => $accountId, 'updated_at' => now()]);
        }

        $link = $this->client(v2: true)->post('v2/core/account_links', [
            'account' => $accountId,
            'use_case' => [
                'type' => 'account_onboarding',
                'account_onboarding' => [
                    'return_url' => route('tips.onboarding.return'),
                    'refresh_url' => route('member.monetization'),
                ],
            ],
        ])->throw()->json();

        return $this->stripeUrl($link['url'] ?? null, 'connect.stripe.com', 'accounts.stripe.com');
    }

    public function syncAccount(string $accountId): bool
    {
        return DB::transaction(function () use ($accountId): bool {
            $local = DB::table('creator_tip_accounts')->where('stripe_account_id', $accountId)
                ->where('livemode', $this->livemode())->lockForUpdate()->first();
            if (! $local || $local->disconnected_at) {
                return false;
            }

            $account = $this->get('account', $accountId);
            $ready = ($account['id'] ?? null) === $accountId
                && ($account['country'] ?? null) === 'BR' && ($account['default_currency'] ?? null) === 'brl'
                && ($account['charges_enabled'] ?? null) === true && ($account['payouts_enabled'] ?? null) === true
                && data_get($account, 'capabilities.card_payments') === 'active'
                && data_get($account, 'controller.fees.payer') === 'account'
                && data_get($account, 'controller.losses.payments') === 'stripe'
                && data_get($account, 'controller.stripe_dashboard.type') === 'full';

            DB::table('creator_tip_accounts')->where('id', $local->id)->update(['ready' => $ready, 'updated_at' => now()]);

            return $ready;
        }, 3);
    }

    /** @return array{amount: int, commission: int, estimated_fee: int} */
    public function quote(int $amount): array
    {
        return [
            'amount' => $amount,
            'commission' => intdiv($amount * config('stripe_connect.commission_bps') + 5000, 10000),
            'estimated_fee' => intdiv($amount * config('stripe_connect.estimated_fee_bps') + 5000, 10000)
                + config('stripe_connect.estimated_fee_fixed_cents'),
        ];
    }

    public function checkout(?User $payer, User $creator, string $id, int $amount, int $commission, ?string $guestHash = null, ?string $guestName = null): string
    {
        abort_if($payer === null && $guestHash === null, 403);
        $account = $this->accountFor($creator);
        abort_unless($account?->enabled && $account->stripe_account_id && $this->eligible($creator)
            && $this->syncAccount($account->stripe_account_id), 409, 'Este criador não pode receber gorjetas agora.');

        DB::table('creator_tips')->insertOrIgnore([
            'id' => $id,
            'creator_id' => $creator->id,
            'payer_id' => $payer?->id,
            'guest_checkout_hash' => $guestHash,
            'guest_name' => $guestName,
            'livemode' => $this->livemode(),
            'stripe_account_id' => $account->stripe_account_id,
            'amount_cents' => $amount,
            'quoted_commission_cents' => $commission,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $tip = DB::table('creator_tips')->where('id', $id)->first();
        abort_unless($tip && (int) $tip->payer_id === (int) $payer?->id && (int) $tip->creator_id === $creator->id
            && $tip->guest_checkout_hash === $guestHash && $tip->guest_name === $guestName
            && $tip->stripe_account_id === $account->stripe_account_id && (bool) $tip->livemode === $this->livemode()
            && (int) $tip->amount_cents === $amount && (int) $tip->quoted_commission_cents === $commission
            && ! $tip->paid_at && now()->subMinutes(20)->lessThan($tip->created_at),
            409, 'Esta tentativa de pagamento não pode ser reutilizada.');

        $session = $this->client($tip->stripe_account_id, 'tip-'.$id)->asForm()->post('v1/checkout/sessions', [
            'mode' => 'payment',
            'payment_method_types[0]' => 'card',
            'line_items[0][price_data][currency]' => 'brl',
            'line_items[0][price_data][unit_amount]' => $amount,
            'line_items[0][price_data][product_data][name]' => 'Gorjeta para criador',
            'line_items[0][quantity]' => 1,
            'payment_intent_data[application_fee_amount]' => $commission,
            'payment_intent_data[metadata][creator_tip_id]' => $id,
            'client_reference_id' => $id,
            'expires_at' => Carbon::parse($tip->created_at)->addHour()->timestamp,
            'success_url' => $payer ? route('tips.status', $id)
                : URL::temporarySignedRoute('tips.guest-receipt', Carbon::parse($tip->created_at)->addDays(30), ['tip' => $id]),
            'cancel_url' => route('tips.show', $creator),
            'locale' => 'pt-BR',
        ])->throw()->json();

        $sessionId = $this->requireId($session['id'] ?? null, 'cs');
        if (($session['livemode'] ?? null) !== $this->livemode()) {
            throw new UnexpectedValueException('Ambiente do checkout incompatível.');
        }

        DB::table('creator_tips')->where('id', $id)->whereNull('stripe_session_id')->update([
            'stripe_session_id' => $sessionId, 'updated_at' => now(),
        ]);

        return $this->stripeUrl($session['url'] ?? null, 'checkout.stripe.com');
    }

    /** @return array<string, mixed> */
    public function get(string $path, ?string $account = null, array $parameters = []): array
    {
        return $this->client($account)->get('v1/'.$path, $parameters)->throw()->json();
    }

    /** @return array<string, mixed> */
    public function refundCommission(string $fee, int $amount, int $previous): array
    {
        return $this->client(key: "tip-fee-refund-{$fee}-{$previous}-{$amount}")->asForm()
            ->post('v1/application_fees/'.$fee.'/refunds', ['amount' => $amount])->throw()->json();
    }

    public function requireId(mixed $id, string $prefix): string
    {
        if (! is_string($id) || ! preg_match('/\A'.$prefix.'_[a-zA-Z0-9_]{1,100}\z/', $id)) {
            throw new UnexpectedValueException('Identificador Stripe inválido.');
        }

        return $id;
    }

    private function client(?string $account = null, ?string $key = null, bool $v2 = false): PendingRequest
    {
        abort_unless($this->apiConfigured(), 503, 'A API de gorjetas não está configurada.');

        return Http::baseUrl('https://api.stripe.com')->acceptJson()->withToken((string) config($this->configPrefix().'secret'))
            ->withHeaders(array_filter([
                'Stripe-Version' => $v2 ? '2026-11-18.endive' : '2025-03-31.basil',
                'Stripe-Account' => $account,
                'Idempotency-Key' => $key,
            ]))->connectTimeout(4)->timeout(10);
    }

    private function configPrefix(): string
    {
        return $this->livemode() && ($this->mode === true || filled(config('stripe_connect.live.secret')))
            ? 'stripe_connect.live.'
            : 'stripe_connect.';
    }

    private function stripeUrl(mixed $url, string ...$hosts): string
    {
        $parts = is_string($url) ? parse_url($url) : false;
        if (! $parts || ($parts['scheme'] ?? null) !== 'https' || ! in_array($parts['host'] ?? null, $hosts, true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            throw new UnexpectedValueException('Endereço de redirecionamento Stripe inválido.');
        }

        return $url;
    }
}
