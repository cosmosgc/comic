<?php

namespace App\Http\Controllers;

use App\Models\PremiumGift;
use App\Models\SupportPayment;
use App\Models\User;
use App\Services\StripeInvoiceReconciler;
use App\Support\StripeWebhookSignature;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class StripeWebhookController extends Controller
{
    public function __invoke(Request $request, StripeInvoiceReconciler $reconciler): Response
    {
        if (! StripeWebhookSignature::matches($request, (string) config('premium.stripe_webhook_secret'))) {
            return response('Assinatura inválida.', 400);
        }

        $event = json_decode($request->getContent(), true);
        if (! is_array($event) || ! is_string($event['id'] ?? null)) {
            return response('Evento inválido.', 400);
        }

        if (in_array($event['type'] ?? null, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)) {
            return $this->completeOneTimePayment($event);
        }
        if (in_array($event['type'] ?? null, ['charge.refunded', 'charge.dispute.created'], true)) {
            return $this->revokeOneTimePayment($event);
        }
        if (($event['type'] ?? null) === 'invoice.paid') {
            $invoiceId = $event['data']['object']['id'] ?? null;
            if (! is_string($invoiceId) || ! preg_match('/^in_[a-zA-Z0-9]+$/', $invoiceId)) {
                return response('Fatura inválida.', 400);
            }

            if ($reconciler->reconcile($invoiceId) === null) {
                return response('Aguardando vínculo da assinatura.', 503);
            }

            return response('OK');
        }

        if (! in_array($event['type'] ?? null, [
            'customer.subscription.created',
            'customer.subscription.updated',
            'customer.subscription.deleted',
        ], true)) {
            return response('OK');
        }

        $subscription = $event['data']['object'] ?? null;
        $userId = $subscription['metadata']['user_id'] ?? null;
        $customerId = $subscription['customer'] ?? null;
        $subscriptionId = $subscription['id'] ?? null;
        $created = $event['created'] ?? null;

        if (! is_array($subscription) || ! ctype_digit((string) $userId)
            || ! is_string($customerId) || ! str_starts_with($customerId, 'cus_')
            || ! is_string($subscriptionId) || ! str_starts_with($subscriptionId, 'sub_')
            || ! is_int($created) || $created <= 0) {
            return response('Evento inválido.', 400);
        }

        $current = Http::withBasicAuth((string) config('premium.stripe_secret'), '')
            ->connectTimeout(5)->timeout(15)
            ->get('https://api.stripe.com/v1/subscriptions/'.rawurlencode($subscriptionId));

        if ($current->notFound() && $event['type'] === 'customer.subscription.deleted') {
            $subscription['status'] = 'canceled';
        } else {
            $current->throw();
            $subscription = $current->json();
            if (($subscription['id'] ?? null) !== $subscriptionId
                || ($subscription['customer'] ?? null) !== $customerId
                || ($subscription['metadata']['user_id'] ?? null) !== (string) $userId) {
                return response('Assinatura inconsistente.', 400);
            }
        }

        DB::transaction(function () use ($userId, $customerId, $subscriptionId, $created, $subscription): void {
            $user = User::query()->lockForUpdate()->find($userId);
            if (! $user || ($user->stripe_customer_id && $user->stripe_customer_id !== $customerId)
                || User::where('stripe_customer_id', $customerId)->whereKeyNot($userId)->exists()
                || ($user->premium_event_created !== null && $created < $user->premium_event_created)
                || ($user->stripe_subscription_id && $user->stripe_subscription_id !== $subscriptionId
                    && in_array($user->premium_status, ['active', 'trialing'], true)
                    && ! in_array($subscription['status'] ?? null, ['active', 'trialing'], true))) {
                return;
            }

            $legacyPrices = array_filter(config('premium.legacy_prices', []));
            $plan = $subscription['metadata']['premium_plan'] ?? null;
            $amount = $subscription['metadata']['premium_amount'] ?? null;
            $currency = $subscription['metadata']['premium_currency'] ?? null;
            $interval = match ($plan) {
                'monthly' => 'month',
                'yearly' => 'year',
                default => null,
            };
            $matchingPlan = collect($subscription['items']['data'] ?? [])
                ->contains(fn ($item) => in_array($item['price']['id'] ?? null, $legacyPrices, true)
                    || ($interval !== null
                        && is_string($amount) && ctype_digit($amount) && (int) $amount >= 100
                        && in_array($currency, ['brl', 'usd', 'eur'], true)
                        && ($item['price']['recurring']['interval'] ?? null) === $interval
                        && ($item['price']['currency'] ?? null) === $currency
                        && ($item['price']['unit_amount'] ?? null) === (int) $amount
                        && ($item['quantity'] ?? null) === 1));

            $user->stripe_customer_id = $customerId;
            $user->stripe_subscription_id = $subscriptionId;
            $user->premium_event_created = $created;
            $user->premium_status = $matchingPlan ? ($subscription['status'] ?? null) : null;
            if ($user->premium_status !== null && $user->stripe_checkout_attempt !== null
                && ($subscription['metadata']['premium_checkout_key'] ?? null) === $user->stripe_checkout_attempt['key']) {
                $user->stripe_checkout_attempt = null;
            }
            $user->save();
        });

        return response('OK');
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function completeOneTimePayment(array $event): Response
    {
        $sessionId = $event['data']['object']['id'] ?? null;
        if (! is_string($sessionId) || ! str_starts_with($sessionId, 'cs_')) {
            return response('Sessão inválida.', 400);
        }

        $current = Http::withBasicAuth((string) config('premium.stripe_secret'), '')
            ->connectTimeout(5)->timeout(15)
            ->get('https://api.stripe.com/v1/checkout/sessions/'.rawurlencode($sessionId));
        $current->throw();
        $session = $current->json();
        if (($session['id'] ?? null) === $sessionId && ($session['mode'] ?? null) === 'subscription') {
            return response('OK');
        }

        if (($session['id'] ?? null) !== $sessionId || ($session['mode'] ?? null) !== 'payment'
            || ($session['payment_status'] ?? null) !== 'paid'
            || ! is_string($session['payment_intent'] ?? null)
            || ! str_starts_with($session['payment_intent'], 'pi_')) {
            return response('Pagamento não confirmado.', 400);
        }

        $id = $session['metadata']['gift_id'] ?? $session['metadata']['support_payment_id'] ?? null;
        if (! ctype_digit((string) $id)) {
            return response('Pagamento inconsistente.', 400);
        }

        if (($session['metadata']['purpose'] ?? null) === 'premium_gift') {
            DB::transaction(function () use ($id, $sessionId, $session): void {
                $gift = PremiumGift::query()->lockForUpdate()->find($id);
                if (! $gift || $gift->revoked_at || $gift->paid_at
                    || ($gift->stripe_session_id && $gift->stripe_session_id !== $sessionId)
                    || (string) $gift->buyer_id !== (string) ($session['client_reference_id'] ?? '')
                    || $gift->amount_cents !== ($session['amount_total'] ?? null)
                    || $gift->currency !== ($session['currency'] ?? null)) {
                    return;
                }
                $code = strtoupper(bin2hex(random_bytes(16)));
                $gift->stripe_session_id = $sessionId;
                $gift->stripe_payment_intent_id = $session['payment_intent'];
                $gift->code_hash = hash('sha256', $code);
                $gift->code_secret = Crypt::encryptString($code);
                $gift->paid_at = now();
                $gift->code_expires_at = now()->addYear();
                $gift->save();
            });
        } elseif (($session['metadata']['purpose'] ?? null) === 'donation') {
            DB::transaction(function () use ($id, $sessionId, $session): void {
                $payment = SupportPayment::query()->lockForUpdate()->find($id);
                if (! $payment || $payment->paid_at || $payment->refunded_at
                    || ($payment->stripe_session_id && $payment->stripe_session_id !== $sessionId)
                    || (string) $payment->user_id !== (string) ($session['client_reference_id'] ?? '')
                    || $payment->amount_cents !== ($session['amount_total'] ?? null)
                    || $payment->currency !== ($session['currency'] ?? null)) {
                    return;
                }
                $payment->stripe_session_id = $sessionId;
                $payment->stripe_payment_intent_id = $session['payment_intent'];
                $payment->paid_at = now();
                $payment->save();
            });
        }

        return response('OK');
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function revokeOneTimePayment(array $event): Response
    {
        $paymentIntent = $event['data']['object']['payment_intent'] ?? null;
        if (! is_string($paymentIntent) || ! str_starts_with($paymentIntent, 'pi_')) {
            return response('OK');
        }
        DB::table('support_refunds')->insertOrIgnore([
            'stripe_payment_intent_id' => $paymentIntent,
            'created_at' => now(),
        ]);

        $known = PremiumGift::query()->where('stripe_payment_intent_id', $paymentIntent)->exists()
            || SupportPayment::query()->where('stripe_payment_intent_id', $paymentIntent)->exists();
        $intent = null;
        if (! $known) {
            $current = Http::withBasicAuth((string) config('premium.stripe_secret'), '')
                ->connectTimeout(5)->timeout(15)
                ->get('https://api.stripe.com/v1/payment_intents/'.rawurlencode($paymentIntent));
            if ($current->notFound()) {
                return response('OK');
            }
            $current->throw();
            $intent = $current->json();
            if (($intent['id'] ?? null) !== $paymentIntent) {
                return response('Pagamento inconsistente.', 400);
            }
        }

        DB::transaction(function () use ($paymentIntent, $intent): void {
            $gift = PremiumGift::query()->where('stripe_payment_intent_id', $paymentIntent)->lockForUpdate()->first();
            if (! $gift && ($intent['metadata']['purpose'] ?? null) === 'premium_gift'
                && ctype_digit((string) ($intent['metadata']['gift_id'] ?? null))) {
                $candidate = PremiumGift::query()->lockForUpdate()->find($intent['metadata']['gift_id']);
                if ($candidate && ! $candidate->stripe_payment_intent_id
                    && $candidate->amount_cents === ($intent['amount'] ?? null)
                    && $candidate->currency === ($intent['currency'] ?? null)) {
                    $candidate->stripe_payment_intent_id = $paymentIntent;
                    $gift = $candidate;
                }
            }
            if ($gift && ! $gift->revoked_at) {
                $gift->revoked_at = now();
                $gift->code_secret = null;
                $gift->save();
                if ($gift->recipient_id) {
                    $recipient = User::query()->lockForUpdate()->find($gift->recipient_id);
                    if ($recipient) {
                        $recipient->premium_gift_expires_at = PremiumGift::query()
                            ->where('recipient_id', $recipient->id)->whereNull('revoked_at')
                            ->where('benefit_until', '>', now())->max('benefit_until');
                        $recipient->save();
                    }
                }
            }

            $payments = SupportPayment::query()->where('stripe_payment_intent_id', $paymentIntent)->lockForUpdate()->get();
            $payment = $payments->firstWhere('kind', 'donation');
            if (! $payment && ($intent['metadata']['purpose'] ?? null) === 'donation'
                && ctype_digit((string) ($intent['metadata']['support_payment_id'] ?? null))) {
                $candidate = SupportPayment::query()->lockForUpdate()->find($intent['metadata']['support_payment_id']);
                if ($candidate && ! $candidate->stripe_payment_intent_id
                    && $candidate->amount_cents === ($intent['amount'] ?? null)
                    && $candidate->currency === ($intent['currency'] ?? null)) {
                    $candidate->stripe_payment_intent_id = $paymentIntent;
                    $payment = $candidate;
                    $payments->push($candidate);
                }
            }
            foreach ($payments as $record) {
                if (! $record->refunded_at) {
                    $record->refunded_at = now();
                    $record->save();
                }
            }
        });

        return response('OK');
    }
}
