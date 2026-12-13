<?php

namespace App\Http\Controllers;

use App\Services\StripeBilling;
use App\Services\StripeConnect;
use Illuminate\Http\Request;
use Illuminate\View\View;

class MemberDashboardController extends Controller
{
    public function __invoke(Request $request, StripeBilling $billing, StripeConnect $stripe): View
    {
        $user = $request->user();

        return view('profile.dashboard', [
            'user' => $user,
            'comics' => $user->comics()->latest()->orderByDesc('id')->paginate(12),
            'totalViews' => $user->comics()->sum('view_count'),
            'followersCount' => $user->followers()->count(),
            'followingCount' => $user->following()->count(),
            'hasSubscription' => in_array($user->premium_status, ['active', 'trialing'], true),
            'subscriptionsAvailable' => $billing->configured(),
            'giftsAvailable' => $billing->giftsConfigured(),
            'portalAvailable' => $billing->portalConfigured($user),
            'tipsAvailable' => $stripe->available($user),
        ]);
    }
}
