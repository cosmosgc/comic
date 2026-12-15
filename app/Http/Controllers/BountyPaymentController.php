<?php

namespace App\Http\Controllers;

use App\Models\TranslationBounty;
use App\Services\BountyPayments;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class BountyPaymentController extends Controller
{
    public function contribute(Request $request, TranslationBounty $bounty, BountyPayments $payments): RedirectResponse
    {
        $data = $request->validate([
            'attempt' => 'required|uuid',
            'amount' => ['required', 'string', 'regex:/\A[0-9]{1,4}(?:[,.][0-9]{1,2})?\z/'],
        ]);
        [$reais, $centavos] = array_pad(preg_split('/[,.]/', $data['amount']), 2, '');
        $amount = (int) $reais * 100 + (int) str_pad($centavos, 2, '0');
        abort_unless($amount > 0, 422, 'Informe um valor maior que zero.');

        return redirect()->away($payments->start($bounty, $request->user(), strtolower($data['attempt']), $amount));
    }

    public function webhook(Request $request, BountyPayments $payments): Response
    {
        $payments->confirm($request);

        return response()->noContent();
    }

    public function refund(Request $request, string $payment, BountyPayments $payments): RedirectResponse
    {
        $payments->refund($request->user(), $payment);

        return back()->with('success', 'Solicitação de devolução registrada.');
    }

    public function payout(TranslationBounty $bounty, BountyPayments $payments): RedirectResponse
    {
        $payments->payout($bounty);

        return back()->with('success', 'Situação do repasse atualizada.');
    }
}
