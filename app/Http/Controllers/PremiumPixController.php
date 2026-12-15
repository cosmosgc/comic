<?php

namespace App\Http\Controllers;

use App\Services\PushinPayPremium;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

class PremiumPixController extends Controller
{
    public function store(Request $request, PushinPayPremium $pix): RedirectResponse
    {
        $webhookUrl = rtrim((string) config('app.url'), '/').route('pushinpay.webhook', absolute: false);
        abort_if(app()->isProduction() && parse_url($webhookUrl, PHP_URL_SCHEME) !== 'https', 503,
            'Configure a URL pública do site com HTTPS para receber os pagamentos Pix.');
        $data = $request->validate(['offer' => ['sometimes', 'required', 'string', 'max:24']]);
        $payment = $pix->start($request->user(), $webhookUrl, $data['offer'] ?? 'premium:monthly');

        return redirect()->route('premium.pix.show', $payment);
    }

    public function show(Request $request, PushinPayPremium $pix, string $payment): Response
    {
        return response()->view('premium.pix', [
            'payment' => $pix->ownedPayment($request->user(), $payment),
        ], headers: ['Cache-Control' => 'private, no-store']);
    }

    public function refresh(Request $request, PushinPayPremium $pix, string $payment): RedirectResponse
    {
        $pix->reconcile($payment, $request->user());

        return redirect()->route('premium.pix.show', $payment);
    }

    public function webhook(Request $request, PushinPayPremium $pix): Response
    {
        $secret = (string) config('services.pushinpay.webhook_secret');
        abort_unless(strlen($secret) >= 32 && hash_equals($secret, (string) $request->header('X-PushinPay-Secret')), 403);
        $id = $request->input('id');
        abort_unless(is_string($id) && Str::isUuid($id), 400);
        $status = $request->input('status');
        if (in_array($status, ['paid', 'canceled', 'cancelled', 'refunded', 'expired'], true)) {
            $confirmed = $pix->reconcile($id, eventStatus: $status);
            $awaitingChange = $status === 'paid' ? in_array($confirmed, ['pending', 'expired'], true)
                : in_array($confirmed, ['pending', 'paid'], true);
            abort_if($awaitingChange, 503, 'A alteração ainda não apareceu na API da PushinPay.', ['Retry-After' => '60']);
        }

        return response()->noContent();
    }
}
