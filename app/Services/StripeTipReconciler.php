<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use UnexpectedValueException;

class StripeTipReconciler
{
    public function __construct(private StripeConnect $stripe) {}

    /** @param array<string, mixed> $object */
    public function receive(string $type, array $object, ?string $account): void
    {
        if ($type === 'account.application.deauthorized') {
            DB::table('creator_tip_accounts')->where('stripe_account_id', $account)->where('livemode', $this->stripe->livemode())
                ->update(['ready' => false, 'disconnected_at' => now(), 'updated_at' => now()]);

            return;
        }

        if (! $this->stripe->apiConfigured()) {
            abort_if(config('stripe_connect.enabled'), 503, 'API Stripe Connect indisponível.');

            return;
        }

        if (in_array($type, ['account.updated', 'capability.updated', 'payout.failed', 'payout.paid'], true)) {
            $this->stripe->syncAccount($account);

            return;
        }

        if ($type === 'payment_intent.payment_failed') {
            return;
        }

        $intent = $type === 'payment_intent.succeeded' ? ($object['id'] ?? null) : ($object['payment_intent'] ?? null);
        $charge = null;
        if ($account === null) {
            $feeId = $this->stripe->requireId($object['fee'] ?? $object['id'] ?? null, 'fee');
            $fee = $this->stripe->get('application_fees/'.$feeId);
            $account = $this->stripe->requireId($fee['account'] ?? null, 'acct');
            $charge = $fee['charge'] ?? null;
        } elseif (in_array($type, ['charge.updated', 'charge.refunded'], true)) {
            $charge = $object['id'] ?? null;
        } else {
            $charge = $object['charge'] ?? null;
        }

        if (! $this->tracksAccount($account)) {
            return;
        }

        if ($intent === null && $charge !== null) {
            $chargeId = $this->stripe->requireId($charge, 'ch');
            $intent = $this->stripe->get('charges/'.$chargeId, $account)['payment_intent'] ?? null;
        }

        if ($intent === null) {
            return;
        }

        $this->reconcile($account, $this->stripe->requireId($intent, 'pi'));
    }

    private function tracksAccount(string $account): bool
    {
        return DB::table('creator_tip_accounts')->where('stripe_account_id', $account)->where('livemode', $this->stripe->livemode())->exists()
            || DB::table('creator_tips')->where('stripe_account_id', $account)->where('livemode', $this->stripe->livemode())->exists();
    }

    private function reconcile(string $account, string $intentId): void
    {
        $intent = $this->stripe->get('payment_intents/'.$intentId, $account);
        $id = data_get($intent, 'metadata.creator_tip_id');
        if (! is_string($id) || ! Str::isUuid($id)) {
            return;
        }

        DB::transaction(function () use ($account, $intentId, $id): void {
            $tip = DB::table('creator_tips')->where('id', $id)->where('stripe_account_id', $account)
                ->where('livemode', $this->stripe->livemode())->lockForUpdate()->first();
            if (! $tip) {
                return;
            }

            if ($tip->stripe_payment_intent_id === null) {
                abort_unless($tip->stripe_session_id, 503, 'Aguardando o vínculo do checkout.');
                $session = $this->stripe->get('checkout/sessions/'.$tip->stripe_session_id, $account);
                if (($session['id'] ?? null) !== $tip->stripe_session_id || ($session['client_reference_id'] ?? null) !== $id
                    || ($session['payment_intent'] ?? null) !== $intentId) {
                    return;
                }
                abort_unless(($session['payment_status'] ?? null) === 'paid', 503, 'Aguardando a confirmação do checkout.');
            }

            $intent = $this->stripe->get('payment_intents/'.$intentId, $account, ['expand' => ['latest_charge.balance_transaction']]);
            if (($intent['status'] ?? null) !== 'succeeded') {
                return;
            }

            $charge = $intent['latest_charge'] ?? null;
            $chargeId = $this->stripe->requireId($charge['id'] ?? null, 'ch');
            if (data_get($intent, 'metadata.creator_tip_id') !== $id || ($intent['id'] ?? null) !== $intentId
                || ($tip->stripe_payment_intent_id !== null && $tip->stripe_payment_intent_id !== $intentId)
                || ($intent['livemode'] ?? null) !== $this->stripe->livemode()
                || ($intent['currency'] ?? null) !== 'brl' || ($intent['amount_received'] ?? null) !== (int) $tip->amount_cents
                || ($intent['application_fee_amount'] ?? null) !== (int) $tip->quoted_commission_cents
                || ($charge['amount'] ?? null) !== (int) $tip->amount_cents || ($charge['paid'] ?? null) !== true) {
                throw new UnexpectedValueException('Valores da gorjeta não conferem com a cobrança Stripe.');
            }

            $refunds = $this->all('refunds', $account, $chargeId);
            $refunded = array_sum(array_column(array_filter($refunds, fn (array $refund): bool => $refund['status'] === 'succeeded'), 'amount'));
            $disputes = ($charge['disputed'] ?? false) || $tip->dispute_status !== null
                ? $this->all('disputes', $account, $chargeId) : [];
            $lost = array_sum(array_column(array_filter($disputes, fn (array $dispute): bool => $dispute['status'] === 'lost'), 'amount'));
            $open = array_filter($disputes, fn (array $dispute): bool => in_array($dispute['status'], ['needs_response', 'under_review'], true));
            $disputeStatus = $open ? 'em análise' : ($lost ? 'perdida' : ($disputes ? 'encerrada' : null));
            $disputed = $lost + array_sum(array_column($open, 'amount'));

            $fee = $this->stripe->get('application_fees', parameters: ['charge' => $chargeId, 'limit' => 2])['data'][0] ?? null;
            $fees = $this->commission($fee, $account, $chargeId, (int) $tip->quoted_commission_cents,
                min((int) $tip->amount_cents, $refunded + $lost), (int) $tip->amount_cents);

            $balance = $charge['balance_transaction'] ?? null;
            $brlBalance = is_array($balance) && ($balance['currency'] ?? null) === 'brl';
            $stripeFee = $brlBalance ? array_sum(array_column(array_filter($balance['fee_details'] ?? [],
                fn (array $detail): bool => ($detail['type'] ?? null) !== 'application_fee'), 'amount')) : null;

            DB::table('creator_tips')->where('id', $tip->id)->update([
                ...$fees,
                'stripe_payment_intent_id' => $intentId,
                'stripe_charge_id' => $chargeId,
                'stripe_fee_cents' => $stripeFee ?? $tip->stripe_fee_cents,
                'creator_net_cents' => $brlBalance ? $balance['net'] : $tip->creator_net_cents,
                'refunded_cents' => $refunded,
                'dispute_status' => $disputeStatus,
                'disputed_cents' => $disputed,
                'paid_at' => $tip->paid_at ?? now()->setTimestamp($charge['created']),
                'updated_at' => now(),
            ]);
        }, 3);
    }

    /** @return list<array<string, mixed>> */
    private function all(string $path, string $account, string $charge): array
    {
        $items = [];
        $parameters = ['charge' => $charge, 'limit' => 100];
        do {
            $page = $this->stripe->get($path, $account, $parameters);
            $items = [...$items, ...$page['data']];
            $last = end($page['data']);
            $parameters['starting_after'] = $last['id'] ?? null;
        } while (($page['has_more'] ?? false) && $parameters['starting_after']);

        return $items;
    }

    /** @return array{stripe_fee_id?: string, commission_cents?: int, commission_refunded_cents?: int} */
    private function commission(?array $fee, string $account, string $charge, int $commission, int $reversed, int $gross): array
    {
        if ($fee === null) {
            if ($reversed > 0) {
                abort(503, 'Aguardando a comissão da gorjeta.');
            }

            return [];
        }

        $id = $this->stripe->requireId($fee['id'] ?? null, 'fee');
        if (($fee['account'] ?? null) !== $account || ($fee['charge'] ?? null) !== $charge
            || ($fee['currency'] ?? null) !== 'brl' || ($fee['amount'] ?? null) !== $commission
            || ($fee['livemode'] ?? null) !== $this->stripe->livemode()) {
            throw new UnexpectedValueException('Comissão Stripe incompatível com a gorjeta.');
        }

        $alreadyRefunded = $fee['amount_refunded'];
        $target = intdiv($commission * $reversed, $gross);
        if ($target > $alreadyRefunded) {
            $difference = $target - $alreadyRefunded;
            $refund = $this->stripe->refundCommission($id, $difference, $alreadyRefunded);
            if (($refund['fee'] ?? null) !== $id || ($refund['amount'] ?? null) !== $difference) {
                throw new UnexpectedValueException('Devolução da comissão não confirmada.');
            }
            $alreadyRefunded = $target;
        }

        return ['stripe_fee_id' => $id, 'commission_cents' => $commission, 'commission_refunded_cents' => $alreadyRefunded];
    }
}
