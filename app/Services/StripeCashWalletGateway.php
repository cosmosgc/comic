<?php

namespace App\Services;

use App\Models\User;
use App\Support\StripeWebhookSignature;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class StripeCashWalletGateway implements CashTopUpLookup, CashWalletGateway
{
    public function __construct(
        private string $account,
        private string $secret,
        private string $webhookSecret,
        private bool $live = false,
    ) {}

    public static function configured(?array $credentials, bool $live): bool
    {
        $mode = $live ? 'live' : 'test';

        return preg_match('/\Aacct_[a-zA-Z0-9]{1,100}\z/', (string) ($credentials['account'] ?? '')) === 1
            && preg_match('/\A(?:sk|rk)_'.$mode.'_\S+\z/', (string) ($credentials['secret'] ?? '')) === 1
            && preg_match('/\Awhsec_\S+\z/', (string) ($credentials['webhook_secret'] ?? '')) === 1;
    }

    public function identifier(): string
    {
        return 'stripe:'.($this->live ? 'live' : 'test').':'.$this->account;
    }

    public function livemode(): bool
    {
        return $this->live;
    }

    public function checkout(string $operation, int $grossCents, string $returnUrl): string
    {
        $this->requireRecentOperation($operation);
        $stripe = $this->platform();
        $session = $stripe->asForm()->withHeader('Idempotency-Key', 'cash-topup-'.$operation)->post('checkout/sessions', [
            'mode' => 'payment',
            'success_url' => $returnUrl,
            'cancel_url' => $returnUrl,
            'client_reference_id' => $operation,
            'payment_method_types' => ['card'],
            'payment_intent_data' => ['metadata' => ['cash_topup' => $operation]],
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => 'brl', 'unit_amount' => $grossCents,
                    'product_data' => ['name' => 'Recarga da carteira'],
                ],
            ]],
        ])->throw()->json();

        $url = $session['url'] ?? '';
        abort_unless(($session['livemode'] ?? null) === $this->live && ($session['client_reference_id'] ?? null) === $operation
            && parse_url($url, PHP_URL_SCHEME) === 'https' && parse_url($url, PHP_URL_HOST) === 'checkout.stripe.com', 502);

        return $url;
    }

    public function confirmedTopUp(Request $request): ?array
    {
        abort_unless(StripeWebhookSignature::matches($request, $this->webhookSecret), 400, 'Assinatura Stripe inválida.');
        $event = json_decode($request->getContent(), true);
        abort_unless(($event['object'] ?? null) === 'event', 400);
        $type = $event['type'] ?? null;
        if (($event['livemode'] ?? null) !== $this->live || isset($event['account'])
            || ! in_array($type, [
                'payment_intent.succeeded', 'charge.updated', 'charge.refunded', 'refund.created', 'refund.updated',
                'charge.dispute.closed',
            ], true)) {
            return null;
        }

        $object = $event['data']['object'] ?? [];
        $intentId = $type === 'payment_intent.succeeded' ? ($object['id'] ?? null) : ($object['payment_intent'] ?? null);
        if (! $this->validId($intentId, 'pi')) {
            return null;
        }

        return $this->topUpFromIntent($this->platform(), $intentId, waitForSettlement: true);
    }

    public function settledTopUp(string $operation): ?array
    {
        abort_unless(Str::isUuid($operation), 422);
        $stripe = $this->platform();
        $page = $stripe->get('payment_intents/search', [
            'query' => "metadata['cash_topup']:'{$operation}' AND status:'succeeded'",
            'limit' => 2,
        ])->throw()->json();
        $intents = $page['data'] ?? null;
        abort_unless(is_array($intents) && count($intents) <= 1 && ($page['has_more'] ?? null) === false, 502);
        $id = $intents[0]['id'] ?? null;
        if ($id === null) {
            return null;
        }
        abort_unless($this->validId($id, 'pi'), 502);

        return $this->topUpFromIntent($stripe, $id, waitForSettlement: false);
    }

    private function topUpFromIntent(PendingRequest $stripe, string $intentId, bool $waitForSettlement): ?array
    {
        $intent = $stripe->get('payment_intents/'.$intentId, ['expand' => ['latest_charge.balance_transaction']])->throw()->json();
        $operation = data_get($intent, 'metadata.cash_topup');
        if (! is_string($operation) || ! Str::isUuid($operation) || ($intent['status'] ?? null) !== 'succeeded') {
            return null;
        }
        $charge = $intent['latest_charge'] ?? [];
        $chargeId = data_get($charge, 'id');
        $gross = $intent['amount_received'] ?? null;
        abort_unless(($intent['id'] ?? null) === $intentId && ($intent['livemode'] ?? null) === $this->live
            && ($intent['currency'] ?? null) === 'brl'
            && is_int($gross) && $gross > 0 && ($intent['amount'] ?? null) === $gross
            && $this->validId($chargeId, 'ch') && data_get($charge, 'payment_intent') === $intentId
            && data_get($charge, 'amount_captured') === $gross, 502);

        $refunded = $this->finalizedAmount($stripe, 'refunds', $chargeId, 'succeeded');
        $disputed = $this->finalizedAmount($stripe, 'disputes', $chargeId, 'lost');
        $reversed = min($gross, $refunded + $disputed);
        if ($reversed !== $gross && data_get($charge, 'balance_transaction.status') !== 'available') {
            abort_if($waitForSettlement, 503, 'A recarga ainda aguarda liquidação pela Stripe.');

            return null;
        }

        return [
            'operation' => $operation, 'reference' => $intentId, 'currency' => 'BRL',
            'amount_cents' => $gross, 'reversed_cents' => $reversed,
        ];
    }

    public function verifiedRecipient(User $user): ?string
    {
        $connect = new StripeConnect($this->live);
        $local = $connect->accountFor($user);
        $recipient = $local->stripe_account_id ?? null;
        if (! $local || ! $local->enabled || $local->disconnected_at || ! $connect->eligible($user)
            || ! $this->validId($recipient, 'acct') || $recipient === $this->account) {
            return null;
        }

        $account = $this->platform()->get('accounts/'.$recipient)->throw()->json();

        return ($account['id'] ?? null) === $recipient && ($account['country'] ?? null) === 'BR'
            && ($account['default_currency'] ?? null) === 'brl' && ($account['payouts_enabled'] ?? null) === true
            && data_get($account, 'capabilities.transfers') === 'active' ? $recipient : null;
    }

    public function withdraw(string $operation, string $recipient, int $netCents): string
    {
        abort_unless($this->validId($recipient, 'acct') && $recipient !== $this->account && $netCents > 0, 409);
        $stripe = $this->platform();
        $group = 'cash-withdrawal-'.$operation;
        $matches = $stripe->get('transfers', ['transfer_group' => $group, 'limit' => 2])->throw()->json('data');
        abort_unless(is_array($matches) && count($matches) <= 1, 502);
        $transfer = $matches[0] ?? null;
        if ($transfer === null) {
            $this->requireRecentOperation($operation);
            $response = $stripe->asForm()->withHeader('Idempotency-Key', $group)->post('transfers', [
                'amount' => $netCents, 'currency' => 'brl', 'destination' => $recipient, 'transfer_group' => $group,
            ]);
            if ($response->status() === 400 && $response->json('error.code') === 'balance_insufficient') {
                return 'pending';
            }
            $transfer = $response->throw()->json();
        }
        abort_unless($this->validId($transfer['id'] ?? null, 'tr') && ($transfer['livemode'] ?? null) === $this->live
            && ($transfer['destination'] ?? null) === $recipient && ($transfer['amount'] ?? null) === $netCents
            && ($transfer['currency'] ?? null) === 'brl' && ($transfer['transfer_group'] ?? null) === $group
            && ($transfer['amount_reversed'] ?? null) === 0, 502);

        return 'paid';
    }

    private function platform(): PendingRequest
    {
        $credentials = ['account' => $this->account, 'secret' => $this->secret, 'webhook_secret' => $this->webhookSecret];
        abort_unless($this->live === app()->isProduction() && (! $this->live || config('cash.stripe_live.enabled') === true)
            && self::configured($credentials, $this->live), 503);
        $stripe = Http::baseUrl('https://api.stripe.com/v1')->withToken($this->secret)->acceptJson()
            ->withHeader('Stripe-Version', '2025-03-31.basil')
            ->withoutRedirecting()->connectTimeout(3)->timeout(8);
        abort_unless($stripe->get('account')->throw()->json('id') === $this->account, 503,
            'A conta Stripe não corresponde à configuração da carteira.');

        return $stripe;
    }

    private function requireRecentOperation(string $operation): void
    {
        $recent = DB::table('cash_operations')->where('id', $operation)->where('gateway', $this->identifier())
            ->where('created_at', '>', now()->subHours(20))->exists();
        abort_unless($recent, 409, 'A janela de reenvio à Stripe venceu. Confira a operação antes de repetir.');
    }

    private function finalizedAmount(PendingRequest $stripe, string $endpoint, string $charge, string $status): int
    {
        $total = 0;
        $query = ['charge' => $charge, 'limit' => 100];
        do {
            $page = $stripe->get($endpoint, $query)->throw()->json();
            abort_unless(is_array($page['data'] ?? null) && is_bool($page['has_more'] ?? null), 502);
            foreach ($page['data'] as $entry) {
                if (($entry['status'] ?? null) === $status) {
                    abort_unless(($entry['charge'] ?? null) === $charge && ($entry['currency'] ?? null) === 'brl'
                        && is_int($entry['amount'] ?? null) && $entry['amount'] > 0, 502);
                    $total += $entry['amount'];
                }
            }
            $cursor = data_get(end($page['data']), 'id');
            abort_if($page['has_more'] && (! $this->validId($cursor, $endpoint === 'refunds' ? 're' : 'du')
                || $cursor === ($query['starting_after'] ?? null)), 502);
            $query['starting_after'] = $cursor;
        } while ($page['has_more']);

        return $total;
    }

    private function validId(mixed $id, string $prefix): bool
    {
        return is_string($id) && preg_match('/\A'.$prefix.'_[a-zA-Z0-9]{1,100}\z/', $id) === 1;
    }
}
