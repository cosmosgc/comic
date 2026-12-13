<?php

namespace App\Http\Controllers;

use App\Models\PremiumGift;
use App\Models\PremiumSetting;
use App\Models\SupportPayment;
use App\Services\StripeBilling;
use App\Services\StripeInvoiceReconciler;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class AdminPremiumController extends Controller
{
    public function index(): View
    {
        $payments = SupportPayment::query()->whereNotNull('paid_at')->whereNull('refunded_at');
        $gifts = PremiumGift::query()->whereNotNull('paid_at')->whereNull('revoked_at');
        $since = now()->startOfMonth();
        $currency = strtolower((string) config('premium.currency'));
        $monthTotal = (clone $payments)->where('currency', $currency)->where('paid_at', '>=', $since)->sum('amount_cents')
            + (clone $gifts)->where('currency', $currency)->where('paid_at', '>=', $since)->sum('amount_cents');
        $totals = collect([(clone $payments)->selectRaw('currency, SUM(amount_cents) as cents')->groupBy('currency')->get(),
            (clone $gifts)->selectRaw('currency, SUM(amount_cents) as cents')->groupBy('currency')->get()])
            ->flatten()->groupBy('currency')->map(fn ($rows) => $rows->sum('cents'))->all();

        return view('admin.premium.settings', [
            'definitions' => PremiumSetting::definitions(),
            'values' => collect(PremiumSetting::definitions())
                ->mapWithKeys(fn (array $definition, string $key) => [$key => config('premium.'.$definition['path'])])
                ->all(),
            'stripeKeyConfigured' => filled(config('premium.stripe_secret')),
            'webhookConfigured' => filled(config('premium.stripe_webhook_secret')),
            'totals' => $totals,
            'monthTotal' => $monthTotal,
            'operatingCostCents' => StripeBilling::operatingCostInCents(),
            'reconciliationCursor' => PremiumSetting::query()->whereKey('invoice_reconciliation_cursor')->value('value'),
        ]);
    }

    public function reconcile(Request $request, StripeInvoiceReconciler $reconciler): RedirectResponse
    {
        abort_unless(filled(config('premium.stripe_secret')), 404);
        $cursor = $request->boolean('restart')
            ? null : PremiumSetting::query()->whereKey('invoice_reconciliation_cursor')->value('value');
        if ($cursor === 'done') {
            return redirect()->route('admin.premium.index')->with('success', 'O histórico já foi verificado. Reinicie para consultar a Stripe novamente.');
        }

        $result = $reconciler->backfillBatch($cursor);
        PremiumSetting::query()->updateOrCreate(['key' => 'invoice_reconciliation_cursor'], [
            'value' => $result['has_more'] ? $result['next'] : 'done',
        ]);

        return redirect()->route('admin.premium.index')->with('success',
            $result['processed'].' fatura(s) de assinatura vinculada(s) nesta etapa. '
            .($result['has_more'] ? 'Continue a conciliação para verificar as anteriores.' : 'Histórico disponível verificado.'));
    }

    public function update(Request $request): RedirectResponse
    {
        $request->validate([
            'enabled' => 'required|boolean',
            'profile_themes' => 'required|boolean',
            'forum_banners' => 'required|boolean',
            'early_access' => 'required|boolean',
            'currency' => 'required|in:BRL,USD,EUR',
            'monthly_amount' => ['nullable', 'string', 'regex:/^[1-9][0-9]{0,4}(?:[,.][0-9]{1,2})?$/'],
            'yearly_amount' => ['nullable', 'string', 'regex:/^[1-9][0-9]{0,4}(?:[,.][0-9]{1,2})?$/'],
            'donations_enabled' => 'required|boolean',
            'donation_goal_amount' => ['nullable', 'string', 'regex:/^[1-9][0-9]{0,4}(?:[,.][0-9]{1,2})?$/'],
            'gifts_enabled' => 'required|boolean',
            'operating_cost_amount' => ['nullable', 'string', 'regex:/^[1-9][0-9]{0,4}(?:[,.][0-9]{1,2})?$/'],
            'donation_small_amount' => ['nullable', 'string', 'regex:/^[1-9][0-9]{0,4}(?:[,.][0-9]{1,2})?$/'],
            'donation_medium_amount' => ['nullable', 'string', 'regex:/^[1-9][0-9]{0,4}(?:[,.][0-9]{1,2})?$/'],
            'donation_large_amount' => ['nullable', 'string', 'regex:/^[1-9][0-9]{0,4}(?:[,.][0-9]{1,2})?$/'],
        ]);

        DB::transaction(function () use ($request): void {
            foreach (PremiumSetting::definitions() as $key => $definition) {
                $value = $definition['type'] === 'bool' ? $request->boolean($key) : $request->input($key);
                PremiumSetting::store($key, $definition['type'] === 'amount' && $value !== null
                    ? str_replace(',', '.', $value)
                    : $value);
            }
        });

        PremiumSetting::applyToConfig();

        return redirect()->route('admin.premium.index')->with('success', 'Configurações do premium salvas.');
    }
}
