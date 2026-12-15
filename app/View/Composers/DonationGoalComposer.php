<?php

namespace App\View\Composers;

use App\Models\PremiumGift;
use App\Models\SupportPayment;
use App\Services\CreatorTipReport;
use App\Services\PushinPayPremium;
use App\Services\StripeBilling;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class DonationGoalComposer
{
    public function __construct(private StripeBilling $billing, private CreatorTipReport $tips, private PushinPayPremium $pix) {}

    public function compose(View $view): void
    {
        $goal = StripeBilling::donationGoalInCents();
        $currency = config('premium.currency');
        if ($goal <= 0 || ! in_array($currency, ['BRL', 'USD', 'EUR'], true)) {
            return;
        }

        $start = now('UTC')->startOfMonth();
        $currencyCode = strtolower($currency);
        $month = $start->format('Y-m');
        $end = $start->copy()->addMonth();
        $raised = Cache::remember('navbar-community-goal:'.$month.':'.$currencyCode, 120, function () use ($month, $currencyCode, $start, $end): int {
            $support = SupportPayment::query()
                ->where('currency', $currencyCode)
                ->where(function (Builder $query): void {
                    $query->where(fn (Builder $donations) => $donations->where('kind', 'donation')
                        ->whereRaw("stripe_session_id LIKE ? ESCAPE '!'", ['cs!_live!_%']))
                        ->orWhere(fn (Builder $subscriptions) => $subscriptions->where('kind', 'subscription')
                            ->where('livemode', true))
                        ->orWhere(fn (Builder $pix) => $pix->whereNotNull('pushinpay_payment_id')->where('livemode', true));
                })
                ->whereNull('refunded_at')
                ->where('paid_at', '>=', $start)
                ->where('paid_at', '<', $end)
                ->sum('amount_cents');
            $gifts = PremiumGift::query()->where('currency', $currencyCode)
                ->where(fn (Builder $payments) => $payments->whereRaw("stripe_session_id LIKE ? ESCAPE '!'", ['cs!_live!_%'])
                    ->orWhereIn('pushinpay_payment_id', DB::table('premium_pix_payments')->where('livemode', true)->select('id')))
                ->whereNull('revoked_at')
                ->where('paid_at', '>=', $start)->where('paid_at', '<', $end)
                ->sum('amount_cents');
            $tips = $currencyCode === 'brl' ? $this->tips->monthly($month, true)
                ->where('disputed_cents', 0)->whereColumn('amount_cents', '>=', 'refunded_cents')
                ->selectRaw('SUM(amount_cents - refunded_cents) as confirmed_cents')->value('confirmed_cents') : 0;

            return (int) $support + (int) $gifts + (int) $tips;
        });

        $symbol = match ($currency) {
            'BRL' => 'R$',
            'USD' => 'US$',
            'EUR' => '€',
        };

        $pixOffers = $this->pix->offers();
        $view->with([
            'donationGoal' => $goal,
            'donationRaised' => $raised,
            'donationCurrencySymbol' => $symbol,
            'canDonate' => (app()->isProduction() && array_intersect_key($pixOffers, array_flip(['donation:small', 'donation:medium', 'donation:large'])) !== [])
                || ($this->billing->donationsConfigured() && filled(config('premium.stripe_webhook_secret'))
                    && preg_match('/\A(?:sk|rk)_live_/', (string) config('premium.stripe_secret')) === 1),
        ]);
    }
}
