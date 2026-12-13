<?php

namespace App\Http\Controllers;

use App\Models\PremiumSetting;
use App\Services\CreatorTipReport;
use App\Services\StripeConnect;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminCreatorTipController extends Controller
{
    public function index(StripeConnect $stripe): View
    {
        $environments = [];
        foreach (['sandbox' => false, 'live' => true] as $label => $livemode) {
            $environment = new StripeConnect($livemode);
            $events = DB::table('stripe_connect_events')->where('livemode', $livemode);
            $environments[$label] = [
                'api' => $environment->apiConfigured(),
                'connected' => filled($environment->webhookSecret(true)),
                'platform' => filled($environment->webhookSecret(false)),
                'latest' => (clone $events)->orderByDesc('received_at')->value('received_at'),
                'payout' => $events->whereIn('type', ['payout.paid', 'payout.failed'])
                    ->orderByDesc('received_at')->first(['type', 'received_at']),
            ];
        }

        return view('admin.creator-tips.settings', [
            'values' => config()->getMany([
                'stripe_connect.enabled', 'stripe_connect.livemode', 'stripe_connect.commission_bps',
                'stripe_connect.estimated_fee_bps', 'stripe_connect.estimated_fee_fixed_cents',
            ]),
            'environments' => $environments,
            'amounts' => $stripe->amounts(),
            'auditEntries' => DB::table('creator_tip_audit_entries')->latest('id')->limit(15)->get()
                ->map(function (object $entry): object {
                    $entry->settings = json_decode($entry->settings, true, flags: JSON_THROW_ON_ERROR);

                    return $entry;
                }),
            'currentMonth' => now('UTC')->format('Y-m'),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $decimal = ['required', 'string', 'regex:/\A[0-9]{1,3}(?:[,.][0-9]{1,2})?\z/'];
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'environment' => ['required', 'in:sandbox,live'],
            'amounts' => ['required', 'array', 'list', 'size:3'],
            'amounts.*' => $decimal,
            'commission' => $decimal,
            'estimated_fee_percent' => $decimal,
            'estimated_fee_fixed' => $decimal,
            'confirm_live' => ['sometimes', 'accepted'],
            'fiscal_note' => ['nullable', 'string', 'max:1200'],
        ], ['regex' => 'Informe um número com até duas casas decimais.']);

        $amounts = array_map($this->hundredths(...), $data['amounts']);
        $commission = $this->hundredths($data['commission']);
        $estimatedPercent = $this->hundredths($data['estimated_fee_percent']);
        $estimatedFixed = $this->hundredths($data['estimated_fee_fixed']);
        $enabled = $request->boolean('enabled');
        $livemode = $data['environment'] === 'live';

        if (min($amounts) < 500 || max($amounts) > StripeConnect::MAX_TIP_CENTS || $amounts[0] >= $amounts[1] || $amounts[1] >= $amounts[2]) {
            throw ValidationException::withMessages(['amounts' => 'Informe três valores diferentes em ordem crescente, de R$ 5,00 a R$ 500,00.']);
        }
        if ($commission < 10 || $commission > 3000) {
            throw ValidationException::withMessages(['commission' => 'A comissão deve ficar entre 0,10% e 30%.']);
        }
        $minimum = $amounts[0];
        $deductions = intdiv($minimum * $commission + 5000, 10000)
            + intdiv($minimum * $estimatedPercent + 5000, 10000) + $estimatedFixed;
        if ($deductions >= $minimum) {
            throw ValidationException::withMessages(['estimated_fee_percent' => 'A comissão e a tarifa estimada devem deixar um valor líquido positivo na menor gorjeta.']);
        }
        if ($enabled && ! (new StripeConnect($livemode))->hasCredentials()) {
            throw ValidationException::withMessages(['environment' => 'Configure a chave da API e os dois segredos de webhook deste ambiente no servidor antes de habilitar a oferta.']);
        }
        $confirmedByOperator = $enabled && $livemode && $request->boolean('confirm_live');
        if ($enabled && $livemode && (! config('stripe_connect.enabled') || ! config('stripe_connect.livemode'))) {
            if (! $confirmedByOperator) {
                throw ValidationException::withMessages(['confirm_live' => 'Registre sua declaração antes de ativar cobranças reais.']);
            }
            if (blank($data['fiscal_note'] ?? null)) {
                throw ValidationException::withMessages(['fiscal_note' => 'Registre a situação fiscal e a decisão do operador para ativar cobranças reais.']);
            }
        }

        $settings = [
            'enabled' => $enabled,
            'livemode' => $livemode,
            'amounts' => $amounts,
            'commission_bps' => $commission,
            'estimated_fee_bps' => $estimatedPercent,
            'estimated_fee_fixed_cents' => $estimatedFixed,
        ];
        DB::transaction(function () use ($request, $settings, $confirmedByOperator, $data): void {
            DB::table('creator_tip_audit_entries')->insert([
                'actor_id' => $request->user()->id,
                'confirmed_by_operator' => $confirmedByOperator,
                'settings' => json_encode($settings, JSON_THROW_ON_ERROR),
                'note' => $data['fiscal_note'] ?? null,
                'created_at' => now(),
            ]);
            PremiumSetting::storeConnectSettings($settings);
        });

        return redirect()->route('admin.creator-tips.index')->with('success', 'Configurações de gorjetas salvas.');
    }

    public function report(Request $request, CreatorTipReport $report): View
    {
        $filters = $request->validate([
            'environment' => ['nullable', 'in:live,sandbox'],
            'month' => ['nullable', 'date_format:Y-m'],
        ]);
        $environment = $filters['environment'] ?? 'live';
        $month = $filters['month'] ?? now('UTC')->format('Y-m');

        return view('admin.creator-tips.report', [
            ...$report->overview($month, $environment === 'live'),
            'environment' => $environment,
            'month' => $month,
        ]);
    }

    public function export(Request $request, CreatorTipReport $report): StreamedResponse
    {
        $filters = $request->validate([
            'environment' => ['required', 'in:live,sandbox'],
            'month' => ['required', 'date_format:Y-m'],
        ]);
        $columns = [
            'id' => 'Gorjeta', 'paid_at' => 'Pagamento confirmado em (UTC)',
            'stripe_account_id' => 'Conta Stripe', 'stripe_payment_intent_id' => 'PaymentIntent',
            'stripe_charge_id' => 'Cobrança Stripe', 'stripe_fee_id' => 'Comissão Stripe',
            'amount_cents' => 'Bruto (centavos de BRL)', 'commission_cents' => 'Comissão confirmada (centavos)',
            'stripe_fee_cents' => 'Tarifa inicial Stripe (centavos)', 'creator_net_cents' => 'Líquido inicial (centavos)',
            'refunded_cents' => 'Estorno confirmado (centavos)', 'commission_refunded_cents' => 'Comissão devolvida (centavos)',
            'disputed_cents' => 'Valor em contestação ou perdido (centavos)', 'dispute_status' => 'Situação da contestação',
        ];
        $payments = $report->monthly($filters['month'], $filters['environment'] === 'live')->select(array_keys($columns));

        return response()->streamDownload(function () use ($payments, $columns): void {
            $output = fopen('php://output', 'w');
            fputcsv($output, array_values($columns), ';', '"', '');
            foreach ($payments->lazyById() as $payment) {
                fputcsv($output, array_values((array) $payment), ';', '"', '');
            }
            fclose($output);
        }, 'gorjetas-'.$filters['environment'].'-'.$filters['month'].'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function hundredths(string $value): int
    {
        [$whole, $fraction] = array_pad(explode('.', str_replace(',', '.', $value), 2), 2, '');

        return (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
    }
}
