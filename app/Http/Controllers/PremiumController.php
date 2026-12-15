<?php

namespace App\Http\Controllers;

use App\Models\PremiumGift;
use App\Services\PushinPayPremium;
use App\Services\StripeBilling;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PremiumController extends Controller
{
    public function index(Request $request, StripeBilling $billing, PushinPayPremium $pix): View
    {
        return view('premium.index', [
            'user' => $request->user(),
            'available' => $billing->configured(),
            'pixOffers' => $pix->offers(),
            'pixPayments' => $pix->recentPayments($request->user()),
            'donationsAvailable' => $billing->donationsConfigured(),
            'giftsAvailable' => $billing->giftsConfigured(),
            'gifts' => PremiumGift::query()->where('buyer_id', $request->user()->id)
                ->whereNotNull('paid_at')->latest()->limit(10)->get(),
            'portalAvailable' => $billing->portalConfigured($request->user()),
        ]);
    }

    public function checkout(Request $request, StripeBilling $billing): RedirectResponse
    {
        $data = $request->validate(['plan' => 'required|in:monthly,yearly']);

        return redirect()->away($billing->checkout($request->user(), $data['plan']));
    }

    public function portal(Request $request, StripeBilling $billing): RedirectResponse
    {
        return redirect()->away($billing->portal($request->user()));
    }

    public function donate(Request $request, StripeBilling $billing): RedirectResponse
    {
        $data = $request->validate(['option' => 'required|in:small,medium,large']);

        return redirect()->away($billing->donationCheckout($request->user(), $data['option']));
    }
}
