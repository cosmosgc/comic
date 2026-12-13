<?php

namespace App\Http\Controllers;

use App\Models\PremiumGift;
use App\Models\User;
use App\Services\StripeBilling;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PremiumGiftController extends Controller
{
    public function checkout(Request $request, StripeBilling $billing): RedirectResponse
    {
        $data = $request->validate(['months' => 'required|in:1,3,12']);

        return redirect()->away($billing->giftCheckout($request->user(), (int) $data['months']));
    }

    public function redeem(Request $request): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'regex:/^[a-fA-F0-9]{32}$/']]);
        $codeHash = hash('sha256', strtoupper($data['code']));

        DB::transaction(function () use ($codeHash, $request): void {
            $gift = PremiumGift::query()->where('code_hash', $codeHash)->lockForUpdate()->first();
            if (! $gift || ! $gift->paid_at || $gift->redeemed_at || $gift->revoked_at
                || ! $gift->code_expires_at?->isFuture() || $gift->buyer_id === $request->user()->id) {
                throw ValidationException::withMessages(['code' => 'Código inválido, vencido ou já utilizado.']);
            }

            $recipient = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            if ($recipient->premium_gift_expires_at?->isFuture()) {
                throw ValidationException::withMessages(['code' => 'Aguarde o fim do seu presente atual para resgatar outro.']);
            }
            $expiresAt = now()->addMonthsNoOverflow($gift->months);

            $gift->recipient_id = $recipient->id;
            $gift->redeemed_at = now();
            $gift->benefit_until = $expiresAt;
            $gift->code_secret = null;
            $gift->save();

            $recipient->premium_gift_expires_at = $expiresAt;
            $recipient->save();
        });

        return redirect()->route('premium.index')->with('success', 'Presente resgatado! Seu acesso termina automaticamente na data indicada.');
    }
}
