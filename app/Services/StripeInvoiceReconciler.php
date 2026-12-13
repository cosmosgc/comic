<?php

namespace App\Services;

use App\Models\PremiumGift;
use App\Models\SupportPayment;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class StripeInvoiceReconciler
{
    private const STRIPE_API_VERSION = '2025-03-31.basil';

    /** Retorna null quando o vínculo da assinatura ainda está pendente. */
    public function reconcile(string $invoiceId): ?bool
    {
        if (! preg_match('/^in_[a-zA-Z0-9]+$/', $invoiceId)) {
            throw new \InvalidArgumentException('Identificador da fatura inválido.');
        }

        $response = $this->client()
            ->get('https://api.stripe.com/v1/invoices/'.$invoiceId);
        $response->throw();
        $invoice = $response->json();

        if (! is_array($invoice) || ($invoice['id'] ?? null) !== $invoiceId) {
            throw new \UnexpectedValueException('Resposta de fatura inconsistente.');
        }

        return $this->record($invoice);
    }

    /**
     * @return array{processed: int, next: ?string, has_more: bool}
     */
    public function backfillBatch(?string $cursor): array
    {
        $parameters = ['status' => 'paid', 'limit' => 5];
        if ($cursor !== null) {
            if (! preg_match('/^in_[a-zA-Z0-9]+$/', $cursor)) {
                throw new \InvalidArgumentException('Cursor da conciliação inválido.');
            }
            $parameters['starting_after'] = $cursor;
        }

        $response = $this->client()
            ->get('https://api.stripe.com/v1/invoices', $parameters);
        $response->throw();
        $page = $response->json();
        if (! is_array($page['data'] ?? null) || ! is_bool($page['has_more'] ?? null)) {
            throw new \UnexpectedValueException('Lista de faturas inválida.');
        }

        $processed = 0;
        $next = $cursor;
        foreach ($page['data'] as $invoice) {
            if (! is_array($invoice) || ! preg_match('/^in_[a-zA-Z0-9]+$/', (string) ($invoice['id'] ?? ''))) {
                throw new \UnexpectedValueException('Fatura inválida na conciliação.');
            }
            if ($this->record($invoice)) {
                $processed++;
            }
            $next = $invoice['id'];
        }
        if ($page['has_more'] && $next === $cursor) {
            throw new \UnexpectedValueException('A Stripe não retornou o cursor esperado.');
        }

        return ['processed' => $processed, 'next' => $next, 'has_more' => $page['has_more']];
    }

    /**
     * @param  array<string, mixed>  $invoice
     */
    private function record(array $invoice): ?bool
    {
        $invoiceId = $invoice['id'] ?? null;
        $subscriptionId = data_get($invoice, 'parent.subscription_details.subscription') ?? ($invoice['subscription'] ?? null);
        $customerId = $invoice['customer'] ?? null;
        $currency = $invoice['currency'] ?? null;
        if (! is_string($invoiceId) || ! str_starts_with($invoiceId, 'in_')
            || ! is_string($subscriptionId) || ! str_starts_with($subscriptionId, 'sub_')
            || ! is_string($customerId) || ! str_starts_with($customerId, 'cus_')
            || ! in_array($currency, ['brl', 'usd', 'eur'], true)
            || ($invoice['status'] ?? null) !== 'paid'
            || ! is_int($invoice['amount_paid'] ?? null) || $invoice['amount_paid'] <= 0) {
            return false;
        }

        $user = User::query()->where('stripe_customer_id', $customerId)
            ->where('stripe_subscription_id', $subscriptionId)->first();
        $subscriptionDetails = data_get($invoice, 'parent.subscription_details') ?? ($invoice['subscription_details'] ?? []);
        $metadata = $subscriptionDetails['metadata'] ?? [];
        $metadataUserId = $metadata['user_id'] ?? null;
        if (! $user && ctype_digit((string) $metadataUserId)) {
            $user = User::query()->whereKey($metadataUserId)
                ->where('stripe_customer_id', $customerId)->first();
        }
        if (! $user) {
            $legacyPrices = array_filter(config('premium.legacy_prices', []));
            $isLegacy = collect($invoice['lines']['data'] ?? [])
                ->contains(fn ($line) => in_array(data_get($line, 'pricing.price_details.price') ?? ($line['price']['id'] ?? null), $legacyPrices, true));
            if ($isLegacy) {
                $user = User::query()->where('stripe_customer_id', $customerId)->first();
            }

            if (! $user && ctype_digit((string) $metadataUserId)
                && ($isLegacy || in_array($metadata['premium_plan'] ?? null, ['monthly', 'yearly'], true))
                && User::query()->whereKey($metadataUserId)->whereNull('stripe_customer_id')->exists()) {
                return null;
            }
        }
        if (! $user) {
            return false;
        }

        $response = $this->client()
            ->get('https://api.stripe.com/v1/invoice_payments', ['invoice' => $invoiceId, 'limit' => 100]);
        $response->throw();
        $page = $response->json();
        if (! is_array($page['data'] ?? null) || ($page['has_more'] ?? null) !== false) {
            throw new \UnexpectedValueException('Lista de pagamentos da fatura incompleta.');
        }

        $sum = 0;
        $verified = [];
        foreach ($page['data'] as $payment) {
            $intentId = data_get($payment, 'payment.payment_intent');
            $cents = $payment['amount_paid'] ?? null;
            if (($payment['status'] ?? null) !== 'paid' || ($payment['payment']['type'] ?? null) !== 'payment_intent') {
                continue;
            }
            if (! is_string($intentId) || ! str_starts_with($intentId, 'pi_')
                || ! is_int($cents) || $cents <= 0
                || ($payment['invoice'] ?? null) !== $invoiceId
                || ($payment['currency'] ?? null) !== $currency
                || ! is_string($payment['id'] ?? null) || ! str_starts_with($payment['id'], 'inpay_')) {
                throw new \UnexpectedValueException('Pagamento da fatura inválido.');
            }

            $intentResponse = $this->client()
                ->get('https://api.stripe.com/v1/payment_intents/'.rawurlencode($intentId), ['expand[]' => 'latest_charge']);
            $intentResponse->throw();
            $intent = $intentResponse->json();
            $charge = $intent['latest_charge'] ?? null;
            if (($intent['id'] ?? null) !== $intentId || ($intent['status'] ?? null) !== 'succeeded'
                || ($intent['customer'] ?? null) !== $customerId || ($intent['currency'] ?? null) !== $currency
                || ! is_int($intent['amount_received'] ?? null) || $intent['amount_received'] < $cents
                || ! is_array($charge) || ($charge['payment_intent'] ?? null) !== $intentId) {
                throw new \UnexpectedValueException('Pagamento não confirmado pela Stripe.');
            }
            $verified[] = [
                'payment' => $payment,
                'refunded' => ($charge['refunded'] ?? false) === true
                    || ($charge['disputed'] ?? false) === true
                    || (int) ($charge['amount_refunded'] ?? 0) > 0,
            ];
            $sum += $cents;
        }
        if ($sum > $invoice['amount_paid']) {
            throw new \UnexpectedValueException('Pagamentos excedem a fatura.');
        }

        DB::transaction(function () use ($verified, $invoice, $invoiceId, $currency, $user): void {
            $livemode = $invoice['livemode'] ?? null;
            foreach ($verified as $item) {
                $payment = $item['payment'];
                $intentId = data_get($payment, 'payment.payment_intent');
                $paymentId = $payment['id'] ?? null;
                $cents = $payment['amount_paid'];
                if ($item['refunded']) {
                    DB::table('support_refunds')->insertOrIgnore([
                        'stripe_payment_intent_id' => $intentId, 'created_at' => now(),
                    ]);
                }
                if (PremiumGift::query()->where('stripe_payment_intent_id', $intentId)->exists()
                    || SupportPayment::query()->where('stripe_payment_intent_id', $intentId)->where('kind', 'donation')->exists()) {
                    continue;
                }

                $existing = SupportPayment::query()->where('stripe_invoice_payment_id', $paymentId)->lockForUpdate()->first();
                if ($existing) {
                    if ($existing->stripe_invoice_id !== $invoiceId || $existing->stripe_payment_intent_id !== $intentId
                        || $existing->user_id !== $user->id || $existing->amount_cents !== $cents) {
                        throw new \UnexpectedValueException('Pagamento da fatura inconsistente.');
                    }
                    if ($item['refunded'] && ! $existing->refunded_at) {
                        $existing->refunded_at = now();
                    }
                    if (is_bool($livemode) && $existing->livemode === null) {
                        $existing->livemode = $livemode;
                    }
                    if ($existing->isDirty()) {
                        $existing->save();
                    }

                    continue;
                }
                $paidTimestamp = data_get($payment, 'status_transitions.paid_at')
                    ?? data_get($invoice, 'status_transitions.paid_at') ?? ($invoice['created'] ?? null);
                if (! is_int($paidTimestamp) || $paidTimestamp <= 0) {
                    throw new \UnexpectedValueException('Data do pagamento inválida.');
                }
                SupportPayment::create([
                    'user_id' => $user->id,
                    'kind' => 'subscription',
                    'livemode' => is_bool($livemode) ? $livemode : null,
                    'stripe_invoice_id' => $invoiceId,
                    'stripe_invoice_payment_id' => $paymentId,
                    'stripe_payment_intent_id' => $intentId,
                    'amount_cents' => $cents,
                    'currency' => $currency,
                    'paid_at' => Carbon::createFromTimestampUTC($paidTimestamp),
                    'refunded_at' => DB::table('support_refunds')->where('stripe_payment_intent_id', $intentId)->exists()
                        ? now() : null,
                ]);
            }
        });

        return true;
    }

    private function client(): PendingRequest
    {
        return Http::withBasicAuth((string) config('premium.stripe_secret'), '')
            ->withHeaders(['Stripe-Version' => self::STRIPE_API_VERSION])
            ->connectTimeout(5)
            ->timeout(15);
    }
}
