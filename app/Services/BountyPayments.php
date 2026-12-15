<?php

namespace App\Services;

use App\Models\TranslationBounty;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BountyPayments
{
    public function gateway(): ?BountyPaymentGateway
    {
        if (! app()->bound(BountyPaymentGateway::class)) {
            return null;
        }
        $gateway = app(BountyPaymentGateway::class);

        return $gateway->livemode() === app()->isProduction() ? $gateway : null;
    }

    public function start(TranslationBounty $bounty, User $user, string $attempt, int $cents): string
    {
        $gateway = $this->requireGateway($bounty->payment_gateway);
        DB::transaction(function () use ($bounty, $user, $attempt, $cents, $gateway): void {
            $locked = TranslationBounty::query()->lockForUpdate()->findOrFail($bounty->id);
            abort_unless($locked->isCashReward() && $locked->acceptsSubmissions(), 409, 'O prazo de contribuição terminou.');
            DB::table('bounty_payments')->insertOrIgnore([
                'id' => $attempt, 'translation_bounty_id' => $locked->id, 'user_id' => $user->id,
                'amount_cents' => $cents, 'gateway' => $gateway->identifier(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $payment = DB::table('bounty_payments')->where('id', $attempt)->firstOrFail();
            abort_unless((int) $payment->user_id === $user->id && (int) $payment->translation_bounty_id === $locked->id
                && $payment->gateway === $gateway->identifier() && (int) $payment->amount_cents === $cents
                && $payment->status === 'pending', 409);
        }, 3);
        $url = $gateway->checkout($attempt, $cents, route('bounties.show', $bounty));
        abort_unless(filter_var($url, FILTER_VALIDATE_URL) && parse_url($url, PHP_URL_SCHEME) === 'https', 502);

        return $url;
    }

    public function confirm(Request $request): void
    {
        $gateway = $this->requireGateway();
        $event = $gateway->confirmedPayment($request);
        if ($event === null) {
            return;
        }
        abort_unless(Str::isUuid($event['attempt']) && $event['currency'] === 'BRL'
            && $event['payment_id'] !== '' && strlen($event['payment_id']) <= 140, 422);
        $payment = DB::table('bounty_payments')->where('id', $event['attempt'])->firstOrFail();
        DB::transaction(function () use ($payment, $event, $gateway): void {
            $bounty = TranslationBounty::query()->lockForUpdate()->findOrFail($payment->translation_bounty_id);
            $locked = DB::table('bounty_payments')->where('id', $payment->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->gateway === $gateway->identifier()
                && (int) $locked->amount_cents === $event['cents']
                && ($locked->payment_id === null || $locked->payment_id === $event['payment_id']), 409);
            if ($locked->status !== 'pending') {
                return;
            }
            $inTime = $bounty->acceptsSubmissions();
            DB::table('bounty_payments')->where('id', $locked->id)->update([
                'payment_id' => $event['payment_id'], 'status' => $inTime ? 'confirmed' : 'refundable', 'updated_at' => now(),
            ]);
            if ($inTime) {
                $bounty->increment('reward_cents', $locked->amount_cents);
            } elseif ($bounty->reward_status === 'returned') {
                $bounty->update(['reward_status' => 'refundable']);
            }
        }, 3);
    }

    public function refund(User $user, string $attempt): void
    {
        $payment = DB::table('bounty_payments')->where('id', $attempt)->where('user_id', $user->id)->firstOrFail();
        if ($payment->status === 'refunded') {
            return;
        }
        $gateway = $this->requireGateway($payment->gateway);
        $payment = DB::transaction(function () use ($payment): object {
            $bounty = TranslationBounty::query()->lockForUpdate()->findOrFail($payment->translation_bounty_id);
            $locked = DB::table('bounty_payments')->where('id', $payment->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($locked->status, ['refundable', 'refunding', 'refunded'], true)
                || ($locked->status === 'confirmed' && $bounty->status !== 'approved' && ! $bounty->acceptsSubmissions()),
                409, 'Este aporte ainda não está disponível para devolução.');
            if ($locked->status !== 'refunded') {
                DB::table('bounty_payments')->where('id', $locked->id)->update(['status' => 'refunding', 'updated_at' => now()]);
            }

            return $locked;
        }, 3);
        if ($payment->status !== 'refunded' && $gateway->refund('bounty-refund-'.$attempt, $payment->payment_id, (int) $payment->amount_cents)) {
            DB::transaction(function () use ($payment, $attempt): void {
                $bounty = TranslationBounty::query()->lockForUpdate()->findOrFail($payment->translation_bounty_id);
                DB::table('bounty_payments')->where('id', $attempt)->where('status', 'refunding')
                    ->update(['status' => 'refunded', 'updated_at' => now()]);
                if (in_array($bounty->status, ['expired', 'cancelled'], true) && ! DB::table('bounty_payments')
                    ->where('translation_bounty_id', $bounty->id)->whereIn('status', ['confirmed', 'refundable', 'refunding'])->exists()) {
                    $bounty->update(['reward_status' => 'returned']);
                }
            }, 3);
        }
    }

    public function recipient(TranslationBounty $bounty, User $winner): string
    {
        $recipient = $this->requireGateway($bounty->payment_gateway)->recipient($winner);
        abort_unless(filled($recipient), 409, 'A pessoa que enviou a tradução ainda não tem uma conta verificada para receber.');

        return $recipient;
    }

    public function payout(TranslationBounty $bounty): void
    {
        $bounty->refresh();
        abort_unless($bounty->isCashReward() && $bounty->status === 'approved', 409);
        if ($bounty->reward_status === 'delivered') {
            return;
        }
        $gateway = $this->requireGateway($bounty->payment_gateway);
        $payments = DB::table('bounty_payments')->where('translation_bounty_id', $bounty->id)
            ->where('status', 'confirmed')->orderBy('id')->get();
        abort_unless($payments->sum('amount_cents') === (int) $bounty->reward_cents && $bounty->payout_recipient, 409);
        if ($gateway->payout('bounty-payout-'.$bounty->id, $bounty->payout_recipient, (int) $bounty->reward_cents, $payments->pluck('payment_id')->all())) {
            TranslationBounty::query()->whereKey($bounty->id)->where('reward_status', 'payout_pending')->update(['reward_status' => 'delivered']);
        }
    }

    private function requireGateway(?string $identifier = null): BountyPaymentGateway
    {
        $gateway = $this->gateway();
        abort_unless($gateway && ($identifier === null || $gateway->identifier() === $identifier), 503,
            'O provedor de recompensas em reais está indisponível.');

        return $gateway;
    }
}
