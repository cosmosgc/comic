<?php

namespace App\Http\Controllers;

use App\Models\PremiumGift;
use App\Models\SupportPayment;
use App\Services\CreatorTipReport;
use App\Services\WorkingCapital;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

class AdminMonetizationController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(Request $request, CreatorTipReport $report, WorkingCapital $capital): View
    {
        $filters = $request->validate([
            'month' => ['nullable', 'date_format:Y-m'],
            'environment' => ['nullable', 'in:live,sandbox'],
        ]);
        $month = $filters['month'] ?? now('UTC')->format('Y-m');
        $environment = $filters['environment'] ?? 'live';
        $start = Carbon::createFromFormat('!Y-m', $month, 'UTC');
        $end = $start->copy()->addMonth();

        $payments = SupportPayment::query()->whereIn('kind', ['subscription', 'donation'])
            ->where('paid_at', '>=', $start)->where('paid_at', '<', $end)
            ->selectRaw('LOWER(currency) as currency, kind, COUNT(*) as payment_count,
                COUNT(refunded_at) as reversed_count,
                SUM(CASE WHEN refunded_at IS NULL THEN amount_cents ELSE 0 END) as confirmed_cents')
            ->groupByRaw('LOWER(currency), kind')->toBase();

        $gifts = PremiumGift::query()->where('paid_at', '>=', $start)->where('paid_at', '<', $end)
            ->selectRaw('LOWER(currency) as currency, ? as kind, COUNT(*) as payment_count,
                COUNT(revoked_at) as reversed_count,
                SUM(CASE WHEN revoked_at IS NULL THEN amount_cents ELSE 0 END) as confirmed_cents', ['gift'])
            ->groupByRaw('LOWER(currency)')->toBase();

        $support = $payments->unionAll($gifts)->get()->groupBy('currency')->sortKeys();
        $tips = $report->totals($month, $environment === 'live');

        return view('admin.monetization', [
            'month' => $month,
            'environment' => $environment,
            'support' => $support,
            'totals' => $tips,
            'retainedCommission' => $tips->commission === null ? null : $tips->commission - $tips->commission_returned,
            'workingCapital' => $capital->overview(),
        ]);
    }

    public function updateWorkingCapital(Request $request, WorkingCapital $capital): RedirectResponse
    {
        $amountRules = ['required', 'string', 'regex:/\A[0-9]{1,9}(?:[,.][0-9]{1,2})?\z/'];
        $capital->save($request->validate(array_fill_keys(array_keys(WorkingCapital::FIELDS), $amountRules), attributes: WorkingCapital::FIELDS));

        return back()->with('workingCapitalSaved', 'Valores do capital de giro atualizados.');
    }
}
