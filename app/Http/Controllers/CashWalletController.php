<?php

namespace App\Http\Controllers;

use App\Models\PremiumSetting;
use App\Models\TranslationBounty;
use App\Services\BountyExpiration;
use App\Services\CashTopUpLookup;
use App\Services\CashWallet;
use App\Support\CashSchedule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class CashWalletController extends Controller
{
    public function index(Request $request, CashWallet $cash, BountyExpiration $expiration): View
    {
        $expiration->expireCashFor($request->user());
        $wallets = DB::table('cash_wallets')->where('user_id', $request->user()->id)->get();
        $gateways = $cash->gateways();
        $topUpLookups = array_keys(array_filter($gateways, fn ($gateway) => $gateway instanceof CashTopUpLookup));
        $quoteGateways = $cash->quoteGateways();
        $entries = DB::table('cash_entries')->join('cash_operations', 'cash_operations.id', '=', 'cash_entries.cash_operation_id')
            ->whereIn('cash_entries.cash_wallet_id', $wallets->pluck('id'))
            ->select('cash_entries.*', 'cash_operations.translation_bounty_id', 'cash_operations.quote', 'cash_operations.reversed_cents')
            ->latest('cash_entries.id')->paginate(15, pageName: 'extrato');
        $pending = DB::table('cash_operations')->whereIn('cash_wallet_id', $wallets->pluck('id'))
            ->where('status', 'pending')->latest()->paginate(15, pageName: 'pendentes');

        return view('cash.index', [
            'wallets' => $wallets, 'gateways' => array_keys($gateways), 'quoteGateways' => $quoteGateways,
            'checkoutGateways' => config('bounties.enabled') ? array_keys($cash->gatewaysForNewOperations()) : [],
            'topUpLookups' => $topUpLookups,
            'defaultGateway' => $cash->enrollmentGateway() ?? ($quoteGateways[0] ?? null),
            'entries' => $entries, 'pending' => $pending,
        ]);
    }

    public function quote(Request $request, CashWallet $cash): View
    {
        $data = $request->validate(['kind' => 'required|in:topup,withdrawal', 'gateway' => 'nullable|string|max:100']);
        $operation = $cash->quote($request->user(), $data['kind'], $this->amount($request), $data['gateway'] ?? null);

        return view('cash.quote', ['operation' => $operation, 'quote' => $cash->amounts($operation)]);
    }

    public function execute(Request $request, CashWallet $cash, string $operation): RedirectResponse
    {
        $url = $cash->execute($request->user(), $operation);

        return $url !== null ? redirect()->away($url) : redirect()->route('cash.index')->with('success', 'Situação da operação atualizada.');
    }

    public function webhook(Request $request, CashWallet $cash, ?string $gateway = null): Response
    {
        $cash->confirmTopUp($request, $gateway);

        return response()->noContent();
    }

    public function refreshTopUp(Request $request, CashWallet $cash, string $operation): RedirectResponse
    {
        $message = $cash->refreshTopUp($request->user(), $operation)
            ? 'Recarga processada. Confira o saldo e o extrato.'
            : 'A recarga ainda não está disponível para crédito.';

        return redirect()->route('cash.index')->with('success', $message);
    }

    public function reserve(Request $request, TranslationBounty $bounty, CashWallet $cash, BountyExpiration $expiration): RedirectResponse
    {
        $data = $request->validate(['attempt' => 'required|uuid']);
        $amount = $this->amount($request);
        $expiration->expireCashFor($request->user());
        $expiration->refreshCashBounty($bounty);
        $cash->reserve($bounty, $request->user(), strtolower($data['attempt']), $amount);

        return redirect()->route('bounties.show', $bounty)->with('success', 'Saldo reservado.');
    }

    public function reconcileWithdrawals(Request $request, CashWallet $cash): RedirectResponse
    {
        $gateways = array_keys($cash->gateways());
        if ($gateways === []) {
            return back()->withErrors(['wallet' => 'Não há um provedor de saques disponível neste ambiente.']);
        }
        $data = $request->validate(['account' => ['nullable', 'string', Rule::in($gateways)]]);

        $count = $cash->reconcilePendingWithdrawals($data['account'] ?? null);

        return back()->with('success', $count.' saque(s) com resultado definitivo registrado. Saques sem confirmação permanecem reservados.');
    }

    public function settings(CashWallet $cash): View
    {
        return view('cash.settings', ['rates' => $cash->rates(), 'gateway' => $cash->gateway()]);
    }

    public function report(Request $request, CashWallet $cash): Response
    {
        $accounts = DB::table('cash_wallets')->distinct()->orderBy('gateway')->pluck('gateway');
        $active = $cash->gateway()?->identifier();
        $enabledAccounts = array_keys($cash->gateways());
        $categories = ['topup' => 'Recarga', 'withdrawal' => 'Saque', 'topup_reversal' => 'Reversão de recarga', 'reservation' => 'Aporte em bounty'];
        $states = ['pending' => 'Pendente', 'complete' => 'Concluída', 'failed' => 'Falhou', 'reserved' => 'Reservada', 'returned' => 'Devolvida'];
        $filters = $request->validate([
            'account' => ['nullable', 'string', Rule::in($accounts->all())],
            'kind' => ['nullable', 'string', Rule::in(array_keys($categories))],
            'status' => ['nullable', 'string', Rule::in(array_keys($states))],
        ]);
        $account = $filters['account'] ?? ($accounts->containsStrict($active) ? $active : $accounts->first());
        $wallets = DB::table('cash_wallets')->where('gateway', $account);
        $balances = (clone $wallets)->selectRaw('COALESCE(SUM(purchased), 0) AS purchased, COALESCE(SUM(reserved), 0) AS reserved,
            COALESCE(SUM(earned), 0) AS earned, COALESCE(SUM(withdrawing), 0) AS withdrawing,
            COALESCE(SUM(reversal_debt), 0) AS reversal_debt, COUNT(CASE WHEN reversal_debt > 0 THEN 1 END) AS debt_accounts')->first();

        $base = DB::table('cash_operations')->where('cash_operations.gateway', $account);
        $pendingWithdrawals = (clone $base)->where('kind', 'withdrawal')->where('is_manual', false)->where('status', 'pending')->count();
        $operations = $base->leftJoin('cash_wallets', 'cash_wallets.id', '=', 'cash_operations.cash_wallet_id')
            ->leftJoin('users', 'users.id', '=', 'cash_wallets.user_id')
            ->select('cash_operations.id', 'cash_operations.kind', 'cash_operations.status', 'cash_operations.units',
                'cash_operations.quote', 'cash_operations.reversed_cents', 'cash_operations.created_at',
                'cash_operations.translation_bounty_id', 'users.name as user_name')
            ->whereIn('cash_operations.status', array_keys($states))
            ->when($filters['kind'] ?? null, fn ($query, $kind) => $query->where('cash_operations.kind', $kind))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('cash_operations.status', $status))
            ->latest('cash_operations.created_at')->orderByDesc('cash_operations.id')->paginate(25)->withQueryString()
            ->through(function (object $operation) use ($cash): object {
                $operation->quote = $operation->quote !== null ? $cash->amounts($operation) : null;

                return $operation;
            });

        $schedule = CashSchedule::statuses();

        return response()->view('cash.report',
            compact('accounts', 'active', 'enabledAccounts', 'account', 'categories', 'states', 'balances', 'pendingWithdrawals', 'operations', 'filters', 'schedule'),
            headers: ['Cache-Control' => 'private, no-store']);
    }

    public function saveSettings(Request $request): RedirectResponse
    {
        $rules = ['cents_per_cash' => 'required|integer|min:1|max:10000'];
        foreach (['provider', 'site'] as $party) {
            foreach (['topup', 'withdrawal'] as $kind) {
                if ($party === 'site' && $kind === 'topup') {
                    continue;
                }
                $rules[$party.'_'.$kind.'_bps'] = 'required|integer|min:0|max:10000';
                $rules[$party.'_'.$kind.'_fixed'] = 'required|integer|min:0|max:100000';
            }
        }
        $rates = array_map('intval', $request->validate($rules));
        DB::transaction(function () use ($rates): void {
            $setting = PremiumSetting::query()->firstOrCreate(['key' => CashWallet::SETTINGS], [
                'value' => json_encode($rates, JSON_THROW_ON_ERROR),
            ]);
            $setting = PremiumSetting::query()->lockForUpdate()->findOrFail($setting->key);
            $previous = json_decode($setting->value, true, flags: JSON_THROW_ON_ERROR);
            abort_if($previous['cents_per_cash'] !== $rates['cents_per_cash'], 409, 'A cotação inicial não pode mudar após a configuração da carteira.');
            $setting->update(['value' => json_encode($rates, JSON_THROW_ON_ERROR)]);
        }, 3);

        return back()->with('success', 'Taxas da carteira salvas.');
    }

    private function amount(Request $request): int
    {
        $data = $request->validate(['amount' => ['required', 'string', 'regex:/\A[0-9]{1,6}(?:[,.][0-9]{1,2})?\z/']]);
        [$whole, $fraction] = array_pad(preg_split('/[,.]/', $data['amount']), 2, '');
        $amount = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
        abort_unless($amount > 0, 422, 'Informe um valor maior que zero.');

        return $amount;
    }
}
