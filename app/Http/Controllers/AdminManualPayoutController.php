<?php

namespace App\Http\Controllers;

use App\Models\TranslationBounty;
use App\Services\CashWallet;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class AdminManualPayoutController extends Controller
{
    public function index(CashWallet $cash): Response
    {
        $wallets = $cash->eligibleManualPayoutWallets()->join('users', 'users.id', '=', 'cash_wallets.user_id')
            ->orderBy('users.name')->orderBy('cash_wallets.id')->paginate(15,
                ['cash_wallets.id', 'cash_wallets.earned', 'cash_wallets.gateway', 'users.name', 'users.handle'],
                'saldos');
        $withdrawals = DB::table('cash_operations')
            ->join('cash_wallets', 'cash_wallets.id', '=', 'cash_operations.cash_wallet_id')
            ->leftJoin('users as recipients', 'recipients.id', '=', 'cash_wallets.user_id')
            ->where('cash_operations.kind', 'withdrawal');

        $manual = (clone $withdrawals)->where('cash_operations.is_manual', true)
            ->leftJoin('users as operators', 'operators.id', '=', 'cash_operations.manual_operator_id')
            ->select('cash_operations.id', 'cash_operations.status', 'cash_operations.quote', 'cash_operations.manual_operator_id',
                'cash_operations.manual_pix_reference', 'cash_operations.updated_at', 'cash_wallets.reversal_debt',
                'recipients.name', 'recipients.handle', 'operators.name as operator_name')
            ->orderByRaw("CASE WHEN cash_operations.status = 'pending' THEN 0 ELSE 1 END")
            ->latest('cash_operations.updated_at')->orderBy('cash_operations.id')->paginate(15, pageName: 'manuais')
            ->through(function (object $operation) use ($cash): object {
                $operation->net = $cash->amounts($operation)['net'];

                return $operation;
            });

        $automatic = $withdrawals->where('cash_operations.is_manual', false)->where('cash_operations.status', 'pending')
            ->orderBy('cash_operations.created_at')->orderBy('cash_operations.id')->paginate(15,
                ['cash_operations.id', 'cash_operations.gateway', 'recipients.name'], 'saques');
        $bounties = TranslationBounty::query()->leftJoin('users as winners', 'winners.id', '=', 'translation_bounties.winner_id')
            ->where('translation_bounties.reward_type', 'brl')->where('translation_bounties.status', 'approved')
            ->where('translation_bounties.reward_status', 'payout_pending')
            ->oldest('translation_bounties.updated_at')->orderBy('translation_bounties.id')->paginate(15,
                ['translation_bounties.id', 'translation_bounties.title', 'translation_bounties.reward_cents',
                    'translation_bounties.payment_gateway', 'winners.name as recipient_name'], 'bounties');

        return response()->view('admin.manual-payouts', compact('wallets', 'manual', 'automatic', 'bounties'),
            headers: ['Cache-Control' => 'private, no-store']);
    }

    public function store(Request $request, CashWallet $cash, int $wallet): RedirectResponse
    {
        $data = $request->validate(['units' => ['required', 'integer', 'min:1']]);
        $cash->reserveManualPayout($request->user(), $wallet, (int) $data['units']);

        return redirect()->route('admin.monetization.payouts.index')->with('success', 'Saldo reservado para repasse manual.');
    }

    public function confirm(Request $request, CashWallet $cash, string $operation): RedirectResponse
    {
        $data = $request->validate([
            'reference' => ['required', 'string', 'regex:/\AE[0-9]{20}[a-zA-Z0-9]{11}\z/'],
        ], ['reference.regex' => 'Informe o ID EndToEnd de 32 caracteres que consta no comprovante Pix.']);
        $cash->finishManualPayout($request->user(), $operation, $data['reference']);

        return redirect()->route('admin.monetization.payouts.index')->with('success', 'Pagamento manual registrado.');
    }

    public function cancel(Request $request, CashWallet $cash, string $operation): RedirectResponse
    {
        $request->validate(['not_sent' => ['accepted']]);
        $cash->finishManualPayout($request->user(), $operation, null);

        return redirect()->route('admin.monetization.payouts.index')->with('success', 'Reserva cancelada. O saldo voltou à carteira.');
    }
}
