<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\StripeConnect;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CreatorTipController extends Controller
{
    public function onboard(Request $request, StripeConnect $stripe): RedirectResponse
    {
        abort_unless($stripe->available($request->user()), 404);
        $request->validate(['eligible' => ['required', 'accepted']]);

        return redirect()->away($stripe->onboarding($request->user()));
    }

    public function onboardingReturn(Request $request, StripeConnect $stripe): RedirectResponse
    {
        abort_unless($stripe->available($request->user()), 404);
        $account = $stripe->accountFor($request->user());
        if ($account?->stripe_account_id) {
            $stripe->syncAccount($account->stripe_account_id);
        }

        return redirect()->route('member.monetization');
    }

    public function preferences(Request $request, StripeConnect $stripe): RedirectResponse
    {
        abort_unless($stripe->available($request->user()), 404);
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        DB::table('creator_tip_accounts')->where('user_id', $request->user()->id)->where('livemode', $stripe->livemode())
            ->update(['enabled' => (bool) $data['enabled'], 'updated_at' => now()]);

        return redirect()->route('member.monetization');
    }

    public function show(Request $request, User $creator, StripeConnect $stripe): View
    {
        $this->authorizePayer($request, $creator, $stripe);
        abort_unless($stripe->canReceive($creator), 404);

        return view('tips.show', [
            'creator' => $creator,
            'quotes' => array_map($stripe->quote(...), $stripe->amounts()),
            'customQuote' => $request->has('custom_amount') ? $this->customQuote($request, $stripe) : null,
            'minimumAmount' => min($stripe->amounts()),
            'maximumAmount' => StripeConnect::MAX_TIP_CENTS,
            'sandbox' => ! $stripe->livemode(),
            'isGuest' => $request->user() === null,
        ]);
    }

    public function store(Request $request, User $creator, StripeConnect $stripe): RedirectResponse
    {
        $this->authorizePayer($request, $creator, $stripe);
        $data = $request->validate([
            'attempt' => ['required', 'uuid'],
            'amount' => ['required_without:custom_amount', Rule::prohibitedIf($request->has('custom_amount')), 'integer', Rule::in($stripe->amounts())],
            'commission' => ['required', 'integer'],
            'estimated_fee' => ['required', 'integer'],
            'guest_name' => ['nullable', 'string', 'max:80'],
        ]);

        $quote = $request->has('custom_amount')
            ? $this->customQuote($request, $stripe)
            : $stripe->quote((int) $data['amount']);
        abort_unless($quote['commission'] === (int) $data['commission'] && $quote['estimated_fee'] === (int) $data['estimated_fee'],
            409, 'Os valores mudaram. Volte à página da gorjeta para conferir a nova estimativa.');

        $payer = $request->user();

        return redirect()->away($stripe->checkout(
            $payer, $creator, strtolower($data['attempt']), $quote['amount'], $quote['commission'],
            $payer ? null : hash('sha256', $request->session()->token()),
            $payer ? null : ($data['guest_name'] ?? null),
        ));
    }

    /** @return array{amount: int, commission: int, estimated_fee: int} */
    private function customQuote(Request $request, StripeConnect $stripe): array
    {
        $data = $request->validate([
            'custom_amount' => ['required', 'string', 'regex:/\A[0-9]{1,3}(?:[,.][0-9]{1,2})?\z/'],
        ], [
            'custom_amount.required' => 'Informe o valor da gorjeta.',
            'custom_amount.regex' => 'Informe o valor em reais, com até duas casas decimais (por exemplo, 17,50).',
        ]);

        [$reais, $centavos] = array_pad(explode('.', str_replace(',', '.', $data['custom_amount']), 2), 2, '');
        $amount = (int) $reais * 100 + (int) str_pad($centavos, 2, '0');
        $minimum = min($stripe->amounts());
        if ($amount < $minimum || $amount > StripeConnect::MAX_TIP_CENTS) {
            throw ValidationException::withMessages(['custom_amount' => sprintf(
                'Escolha um valor de R$ %s a R$ %s.',
                number_format($minimum / 100, 2, ',', '.'),
                number_format(StripeConnect::MAX_TIP_CENTS / 100, 2, ',', '.'),
            )]);
        }

        return $stripe->quote($amount);
    }

    public function status(Request $request, string $tip, StripeConnect $stripe): View
    {
        $receipt = DB::table('creator_tips')->where('id', $tip)->where('payer_id', $request->user()->id)
            ->where('livemode', $stripe->livemode())->firstOrFail();

        return view('tips.status', ['tip' => $receipt]);
    }

    public function guestReceipt(string $tip): Response
    {
        $receipt = DB::table('creator_tips')->where('id', $tip)->whereNotNull('guest_checkout_hash')->firstOrFail();

        return response()->view('tips.status', ['tip' => $receipt], headers: [
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    private function authorizePayer(Request $request, User $creator, StripeConnect $stripe): void
    {
        abort_unless($stripe->available($request->user()), 404);
        abort_if($request->user()?->is($creator), 403);
    }
}
