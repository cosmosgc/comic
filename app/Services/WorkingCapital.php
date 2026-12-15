<?php

namespace App\Services;

use App\Models\PremiumSetting;
use Illuminate\Support\Facades\DB;

class WorkingCapital
{
    public const FIELDS = [
        'bank' => 'Saldo disponível no banco',
        'provider' => 'Saldo disponível no provedor',
        'expenses' => 'Despesas operacionais a cobrir',
        'buffer' => 'Reserva extra para estornos e imprevistos',
    ];

    private const KEY = 'monetization_working_capital';

    public function __construct(private CashWallet $cash) {}

    /** @param array<string, string> $amounts */
    public function save(array $amounts): void
    {
        $cents = [];
        foreach ($amounts as $key => $amount) {
            [$reais, $centavos] = array_pad(preg_split('/[,.]/', $amount), 2, '');
            $cents[$key] = (int) $reais * 100 + (int) str_pad($centavos, 2, '0');
        }
        PremiumSetting::query()->upsert([[
            'key' => self::KEY,
            'value' => json_encode($cents, JSON_THROW_ON_ERROR),
        ]], ['key'], ['value']);
    }

    public function overview(): array
    {
        $setting = PremiumSetting::query()->find(self::KEY);
        $amounts = $setting ? json_decode($setting->value, true, flags: JSON_THROW_ON_ERROR) : [
            'bank' => null,
            'provider' => 0,
            'expenses' => config('premium.currency') === 'BRL' ? StripeBilling::operatingCostInCents() : 0,
            'buffer' => 0,
        ];
        $wallet = $this->walletCommitments();
        $target = $amounts['expenses'] + $amounts['buffer'] + ($wallet['total'] ?? 0);
        $available = $amounts['bank'] === null ? null : $amounts['bank'] + $amounts['provider'];

        return [
            'inputs' => $amounts,
            'updated_at' => $setting?->updated_at,
            'wallet' => $wallet,
            'target' => $target,
            'available' => $available,
            'difference' => $available === null ? null : $available - $target,
        ];
    }

    /** @return array{total: int, withdrawing: int}|null */
    private function walletCommitments(): ?array
    {
        $gateways = array_filter($this->cash->gateways(), fn (CashWalletGateway $gateway): bool => $gateway->livemode());
        if ($gateways === []) {
            return null;
        }
        $rate = $this->cash->rates()['cents_per_cash'] ?? null;
        if (! is_int($rate) || $rate <= 0) {
            return null;
        }

        $balances = DB::table('cash_wallets')->whereIn('gateway', array_keys($gateways))
            ->selectRaw('COALESCE(SUM(purchased + reserved + earned + withdrawing), 0) AS total,
                COALESCE(SUM(withdrawing), 0) AS withdrawing')->first();

        return [
            'total' => $this->cashToBrl((int) $balances->total, $rate),
            'withdrawing' => $this->cashToBrl((int) $balances->withdrawing, $rate),
        ];
    }

    private function cashToBrl(int $units, int $rate): int
    {
        return intdiv($units, 100) * $rate + intdiv($units % 100 * $rate + 99, 100);
    }
}
