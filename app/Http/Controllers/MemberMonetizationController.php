<?php

namespace App\Http\Controllers;

use App\Services\CreatorTipReport;
use App\Services\StripeConnect;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class MemberMonetizationController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(Request $request, StripeConnect $stripe, CreatorTipReport $report): View
    {
        $user = $request->user();
        $canViewSandbox = ! app()->isProduction() || $user->admin_level >= 1;
        $environments = $canViewSandbox ? ['live', 'sandbox'] : ['live'];
        $data = $request->validate([
            'month' => ['nullable', 'date_format:Y-m'],
            'environment' => ['nullable', Rule::in($environments)],
        ]);
        $month = $data['month'] ?? now('UTC')->format('Y-m');
        $environment = $data['environment'] ?? ($stripe->livemode() || ! $canViewSandbox ? 'live' : 'sandbox');
        $tipsAvailable = $stripe->available($user);

        return view('profile.monetization', [
            ...$report->overview($month, $environment === 'live', $user->id),
            'month' => $month,
            'environment' => $environment,
            'canViewSandbox' => $canViewSandbox,
            'tipsAvailable' => $tipsAvailable,
            'tipAccount' => $tipsAvailable ? $stripe->accountFor($user) : null,
            'tipEligible' => $tipsAvailable && $stripe->eligible($user),
            'tipSandbox' => ! $stripe->livemode(),
        ]);
    }
}
