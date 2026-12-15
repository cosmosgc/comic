<?php

namespace App\Services;

use App\Models\PremiumGift;
use App\Models\SupportPayment;
use App\Models\User;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class StripeBilling
{
    public function configured(): bool
    {
        return config('services.stripe.enabled')
            && config('premium.enabled')
            && filled(config('premium.stripe_secret'))
            && filled(config('premium.stripe_webhook_secret'))
            && in_array(config('premium.currency'), ['BRL', 'USD', 'EUR'], true)
            && (self::amountInCents('monthly') > 0 || self::amountInCents('yearly') > 0);
    }

    public static function amountInCents(string $plan): int
    {
        return self::moneyInCents(config('premium.amounts.'.$plan));
    }

    public static function donationAmountInCents(string $option): int
    {
        if (! in_array($option, ['small', 'medium', 'large'], true)) {
            return 0;
        }

        return self::moneyInCents(config('premium.donation_amounts.'.$option));
    }

    private static function moneyInCents(mixed $value): int
    {
        $amount = (string) $value;
        if (! preg_match('/^([1-9][0-9]{0,4})(?:\.([0-9]{1,2}))?$/', $amount, $parts)) {
            return 0;
        }

        return (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '0', 2, '0');
    }

    public function donationsConfigured(): bool
    {
        return config('services.stripe.enabled')
            && config('premium.donations_enabled')
            && filled(config('premium.stripe_secret'))
            && in_array(config('premium.currency'), ['BRL', 'USD', 'EUR'], true)
            && (self::donationAmountInCents('small') > 0
                || self::donationAmountInCents('medium') > 0
                || self::donationAmountInCents('large') > 0);
    }

    public function donationCheckout(User $user, string $option): string
    {
        $amount = self::donationAmountInCents($option);
        abort_unless($this->donationsConfigured() && $amount > 0, 404);

        $payment = SupportPayment::create([
            'user_id' => $user->id,
            'amount_cents' => $amount,
            'currency' => strtolower(config('premium.currency')),
        ]);
        $fields = [
            'mode' => 'payment',
            'line_items[0][price_data][currency]' => strtolower(config('premium.currency')),
            'line_items[0][price_data][unit_amount]' => $amount,
            'line_items[0][price_data][product_data][name]' => 'Apoio avulso ao site',
            'line_items[0][quantity]' => 1,
            'client_reference_id' => (string) $user->id,
            'metadata[purpose]' => 'donation',
            'metadata[support_payment_id]' => (string) $payment->id,
            'payment_intent_data[metadata][purpose]' => 'donation',
            'payment_intent_data[metadata][support_payment_id]' => (string) $payment->id,
            'success_url' => route('premium.index').'?checkout=donation-returned',
            'cancel_url' => route('premium.index').'?checkout=canceled',
        ];

        if ($user->stripe_customer_id) {
            $fields['customer'] = $user->stripe_customer_id;
        } else {
            $fields['customer_email'] = $user->email;
        }

        $session = $this->request('checkout/sessions', $fields)->json();
        if (! is_string($session['id'] ?? null) || ! str_starts_with($session['id'], 'cs_')) {
            throw new \UnexpectedValueException('Sessão de pagamento inválida.');
        }
        $payment->stripe_session_id = $session['id'];
        $payment->save();

        return $this->stripeUrl($session['url'] ?? null, 'checkout.stripe.com');
    }

    public static function giftAmountInCents(int $months): int
    {
        return match ($months) {
            1 => self::amountInCents('monthly'),
            3 => self::amountInCents('monthly') * 3,
            12 => self::amountInCents('yearly') ?: self::amountInCents('monthly') * 12,
            default => 0,
        };
    }

    public static function operatingCostInCents(): int
    {
        return self::moneyInCents(config('premium.operating_cost_amount'));
    }

    public static function donationGoalInCents(): int
    {
        return self::moneyInCents(config('premium.donation_goal_amount'));
    }

    public function giftsConfigured(): bool
    {
        return (bool) config('premium.gifts_enabled') && $this->configured();
    }

    public function giftCheckout(User $buyer, int $months): string
    {
        $amount = self::giftAmountInCents($months);
        abort_unless($this->giftsConfigured() && $amount >= 100 && $amount <= 9999999, 404);

        $gift = PremiumGift::create([
            'buyer_id' => $buyer->id,
            'months' => $months,
            'amount_cents' => $amount,
            'currency' => strtolower(config('premium.currency')),
        ]);
        $fields = [
            'mode' => 'payment',
            'line_items[0][price_data][currency]' => $gift->currency,
            'line_items[0][price_data][unit_amount]' => $amount,
            'line_items[0][price_data][product_data][name]' => 'Presente premium por '.$months.' mês(es)',
            'line_items[0][quantity]' => 1,
            'client_reference_id' => (string) $buyer->id,
            'metadata[purpose]' => 'premium_gift',
            'metadata[gift_id]' => (string) $gift->id,
            'payment_intent_data[metadata][purpose]' => 'premium_gift',
            'payment_intent_data[metadata][gift_id]' => (string) $gift->id,
            'success_url' => route('premium.index').'?checkout=gift-returned',
            'cancel_url' => route('premium.index').'?checkout=canceled',
        ];
        if ($buyer->stripe_customer_id) {
            $fields['customer'] = $buyer->stripe_customer_id;
        } else {
            $fields['customer_email'] = $buyer->email;
        }

        $session = $this->request('checkout/sessions', $fields)->json();
        if (! is_string($session['id'] ?? null) || ! str_starts_with($session['id'], 'cs_')) {
            throw new \UnexpectedValueException('Sessão de pagamento inválida.');
        }
        $gift->stripe_session_id = $session['id'];
        $gift->save();

        return $this->stripeUrl($session['url'] ?? null, 'checkout.stripe.com');
    }

    public function checkout(User $user, string $plan): string
    {
        $amount = self::amountInCents($plan);
        abort_unless($this->configured() && $amount > 0 && in_array($plan, ['monthly', 'yearly'], true), 404);

        $attempt = $this->reserveSubscriptionCheckout($user, $plan, $amount);

        if (isset($attempt['session_id'])) {
            $session = Http::withBasicAuth((string) config('premium.stripe_secret'), '')
                ->connectTimeout(5)
                ->timeout(15)
                ->get('https://api.stripe.com/v1/checkout/sessions/'.rawurlencode($attempt['session_id']))
                ->throw()
                ->json();

            if (($session['id'] ?? null) !== $attempt['session_id'] || ($session['mode'] ?? null) !== 'subscription') {
                throw new \UnexpectedValueException('Sessão de assinatura inconsistente.');
            }

            if (($session['status'] ?? null) === 'open') {
                $this->ensureSamePlan($attempt['plan'], $plan);

                return $this->stripeUrl($session['url'] ?? null, 'checkout.stripe.com');
            }

            $user->refresh();
            $finishedSubscription = ($session['status'] ?? null) === 'complete'
                && $user->stripe_subscription_id !== null
                && $user->stripe_subscription_id === ($session['subscription'] ?? null)
                && in_array($user->premium_status, ['canceled', 'incomplete_expired'], true);
            abort_unless(($session['status'] ?? null) === 'expired' || $finishedSubscription, 409,
                'Já existe um checkout concluído. Aguarde a confirmação ou consulte a assinatura na Stripe.');

            $attempt = $this->reserveSubscriptionCheckout($user, $plan, $amount, $attempt['key']);
        }

        $this->ensureSamePlan($attempt['plan'], $plan);
        abort_if($attempt['created_at'] <= now()->subHours(20)->timestamp, 409,
            'Não foi possível confirmar o checkout anterior. Consulte a Stripe antes de iniciar outro.');

        $session = $this->request('checkout/sessions', $attempt['fields'], $attempt['key'])->json();
        $sessionId = $session['id'] ?? null;
        if (! is_string($sessionId) || ! preg_match('/^cs_[a-zA-Z0-9_]+$/', $sessionId)) {
            throw new \UnexpectedValueException('Sessão de assinatura inválida.');
        }
        $url = $this->stripeUrl($session['url'] ?? null, 'checkout.stripe.com');

        DB::transaction(function () use ($user, $attempt, $sessionId): void {
            $current = User::query()->lockForUpdate()->findOrFail($user->id);
            if (($current->stripe_checkout_attempt['key'] ?? null) === $attempt['key']) {
                $current->stripe_checkout_attempt = [...$attempt, 'session_id' => $sessionId];
                $current->save();
            }
        }, 3);

        return $url;
    }

    /**
     * @return array{key: string, plan: string, created_at: int, fields: array<string, string|int>, session_id?: string}
     */
    private function reserveSubscriptionCheckout(User $user, string $plan, int $amount, ?string $finishedKey = null): array
    {
        return DB::transaction(function () use ($user, $plan, $amount, $finishedKey): array {
            $current = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_if(in_array($current->premium_status, ['active', 'trialing'], true), 403);
            abort_if($current->stripe_subscription_id && in_array($current->premium_status, ['incomplete', 'past_due', 'unpaid', 'paused'], true),
                409, 'Gerencie sua assinatura existente no portal da Stripe antes de iniciar outra.');

            $attempt = $current->stripe_checkout_attempt;
            if ($attempt !== null && $attempt['key'] !== $finishedKey) {
                return $attempt;
            }

            $key = 'premium-checkout-'.Str::uuid();
            $attempt = [
                'key' => $key,
                'plan' => $plan,
                'created_at' => now()->timestamp,
                'fields' => [
                    ...$this->subscriptionCheckoutFields($current, $plan, $amount),
                    'subscription_data[metadata][premium_checkout_key]' => $key,
                ],
            ];
            $current->stripe_checkout_attempt = $attempt;
            $current->save();

            return $attempt;
        }, 3);
    }

    private function ensureSamePlan(string $existingPlan, string $requestedPlan): void
    {
        abort_unless($existingPlan === $requestedPlan, 409,
            'Já existe um checkout aberto para outro plano. Conclua o anterior ou aguarde o vencimento.');
    }

    /** @return array<string, string|int> */
    private function subscriptionCheckoutFields(User $user, string $plan, int $amount): array
    {
        $fields = [
            'mode' => 'subscription',
            'line_items[0][price_data][currency]' => strtolower(config('premium.currency')),
            'line_items[0][price_data][unit_amount]' => $amount,
            'line_items[0][price_data][recurring][interval]' => $plan === 'monthly' ? 'month' : 'year',
            'line_items[0][price_data][product_data][name]' => 'Apoio premium',
            'line_items[0][quantity]' => 1,
            'client_reference_id' => (string) $user->id,
            'subscription_data[metadata][user_id]' => (string) $user->id,
            'subscription_data[metadata][premium_plan]' => $plan,
            'subscription_data[metadata][premium_amount]' => $amount,
            'subscription_data[metadata][premium_currency]' => strtolower(config('premium.currency')),
            'success_url' => route('premium.index').'?checkout=success',
            'cancel_url' => route('premium.index').'?checkout=canceled',
        ];

        if ($user->stripe_customer_id) {
            $fields['customer'] = $user->stripe_customer_id;
        } else {
            $fields['customer_email'] = $user->email;
        }

        return $fields;
    }

    public function portalConfigured(User $user): bool
    {
        return filled(config('premium.stripe_secret')) && filled($user->stripe_customer_id);
    }

    public function portal(User $user): string
    {
        abort_unless($this->portalConfigured($user), 404);

        $session = $this->request('billing_portal/sessions', [
            'customer' => $user->stripe_customer_id,
            'return_url' => route('premium.index'),
        ])->json();

        return $this->stripeUrl($session['url'] ?? null, 'billing.stripe.com');
    }

    /**
     * @param  array<string, string|int>  $fields
     */
    private function request(string $path, array $fields, ?string $idempotencyKey = null): Response
    {
        $client = Http::withBasicAuth((string) config('premium.stripe_secret'), '')
            ->asForm()
            ->connectTimeout(5)
            ->timeout(15);

        if ($idempotencyKey !== null) {
            $client->withHeaders(['Idempotency-Key' => $idempotencyKey]);
        }

        return $client->post('https://api.stripe.com/v1/'.$path, $fields)->throw();
    }

    private function stripeUrl(mixed $url, string $host): string
    {
        if (! is_string($url) || ! str_starts_with($url, 'https://') || parse_url($url, PHP_URL_HOST) !== $host) {
            throw new \UnexpectedValueException('Resposta inesperada da Stripe.');
        }

        return $url;
    }
}
