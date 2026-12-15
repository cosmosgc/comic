<?php

namespace App\Services;

use App\Models\PremiumSetting;
use App\Models\TranslationBounty;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class CashWallet
{
    public const SETTINGS = 'cash_wallet_rates';

    public const TOPUP_SITE_BPS = 1000;

    public const GATEWAY_TAG = 'cash.wallet.gateways';

    /** @return array<string, CashWalletGateway> */
    public function gateways(): array
    {
        $legacy = $this->legacyGateway();
        $gateways = $legacy ? [$legacy->identifier() => $legacy] : [];
        foreach (app()->tagged(self::GATEWAY_TAG) as $gateway) {
            if ($gateway->livemode() === app()->isProduction()) {
                abort_if(isset($gateways[$gateway->identifier()]), 503, 'Há contas de pagamento com identificadores duplicados.');
                $gateways[$gateway->identifier()] = $gateway;
            }
        }

        return $gateways;
    }

    /** @return array<string, CashWalletGateway> */
    public function gatewaysForNewOperations(): array
    {
        $gateways = $this->gateways();

        return array_filter($gateways, $this->acceptsNewOperations(...));
    }

    private function acceptsNewOperations(CashWalletGateway $gateway): bool
    {
        return ! ($gateway instanceof StripeCashWalletGateway) || config('services.stripe.enabled');
    }

    public function gateway(?string $identity = null): ?CashWalletGateway
    {
        $gateways = $this->gatewaysForNewOperations();
        $identity ??= config('cash.default_gateway') ?: null;

        return $identity === null ? (reset($gateways) ?: null) : ($gateways[$identity] ?? null);
    }

    private function legacyGateway(): ?CashWalletGateway
    {
        $gateway = app()->bound(CashWalletGateway::class) ? app(CashWalletGateway::class) : null;

        return $gateway && $gateway->livemode() === app()->isProduction() ? $gateway : null;
    }

    public function rates(): ?array
    {
        $value = PremiumSetting::query()->whereKey(self::SETTINGS)->value('value');

        return $value ? json_decode($value, true, flags: JSON_THROW_ON_ERROR) : null;
    }

    /** @return list<string> */
    public function quoteGateways(): array
    {
        return array_values(array_filter(array_keys($this->gatewaysForNewOperations()), fn (string $identity): bool => $this->quoteRates($identity) !== null));
    }

    public function enrollmentGateway(?string $identity = null): ?string
    {
        $identity = $this->gateway($identity)?->identifier();

        return $identity !== null && $this->quoteRates($identity) !== null ? $identity : null;
    }

    private function quoteRates(string $identity): ?array
    {
        $rates = $this->rates();
        if ($rates === null || $identity === $this->legacyGateway()?->identifier()) {
            return $rates;
        }

        $fees = config('cash.provider_fees')[$identity] ?? null;
        foreach (['provider_topup_bps' => 10000, 'provider_topup_fixed' => 100000, 'provider_withdrawal_bps' => 10000, 'provider_withdrawal_fixed' => 100000] as $key => $maximum) {
            $value = $fees[$key] ?? null;
            if (! is_int($value) || $value < 0 || $value > $maximum) {
                return null;
            }
            $rates[$key] = $value;
        }

        return $rates;
    }

    public function quote(User $user, string $kind, int $amount, ?string $identity = null): object
    {
        $topup = $kind === 'topup';
        abort_if($topup && ! config('bounties.enabled'), 503, 'As recargas estão temporariamente pausadas.');
        $gateway = $this->gateway($identity);
        abort_unless($gateway, 503, 'O provedor da carteira está indisponível.');
        $rates = $this->quoteRates($gateway->identifier());
        abort_unless($rates, 503, 'As taxas da carteira ainda não estão configuradas.');
        $rate = $rates['cents_per_cash'];
        $gross = $topup ? $amount : intdiv($amount * $rate, 100);
        $providerFee = $this->fee($gross, $rates['provider_'.$kind.'_bps'], $rates['provider_'.$kind.'_fixed']);
        $siteFee = $topup
            ? $this->fee($gross, self::TOPUP_SITE_BPS, 0)
            : $this->fee($gross, $rates['site_withdrawal_bps'], $rates['site_withdrawal_fixed']);
        $net = $gross - $providerFee - $siteFee;
        $units = $topup ? intdiv(max(0, $net) * 100, $rate) : $amount;
        abort_if(($topup && $gross < 500) || $net < 1 || $units < 1, 422, 'O valor é insuficiente após aplicar as taxas.');
        $recipient = $topup ? null : $gateway->verifiedRecipient($user);
        abort_unless($topup || filled($recipient), 409, 'Conclua a verificação do recebedor antes de sacar.');
        $wallet = $this->wallet($user->id, $gateway->identifier());
        abort_if(! $topup && $wallet->reversal_debt > 0, 409, 'Há uma pendência de recarga nesta carteira.');
        abort_if(! $topup && $wallet->earned < $units, 422, 'Saldo ganho insuficiente.');

        return DB::transaction(function () use ($wallet, $kind, $units, $gross, $providerFee, $siteFee, $net, $rate, $recipient): object {
            $id = (string) Str::uuid();
            $this->record($id, $wallet, $kind, 'quoted', $units, [
                'gross' => $gross, 'provider_fee' => $providerFee, 'site_fee' => $siteFee, 'net' => $net, 'rate' => $rate,
            ], recipient: $recipient);

            return DB::table('cash_operations')->where('id', $id)->firstOrFail();
        });
    }

    public function ownedOperation(User $user, string $id): object
    {
        return DB::table('cash_operations')->join('cash_wallets', 'cash_wallets.id', '=', 'cash_operations.cash_wallet_id')
            ->where('cash_operations.id', $id)->where('cash_wallets.user_id', $user->id)
            ->select('cash_operations.*')->firstOrFail();
    }

    public function execute(User $user, string $id): ?string
    {
        $operation = $this->ownedOperation($user, $id);
        abort_unless(in_array($operation->kind, ['topup', 'withdrawal'], true), 409);
        if (in_array($operation->status, ['complete', 'failed'], true)) {
            return null;
        }
        abort_if($operation->is_manual, 409, 'Este saque está reservado para repasse manual.');
        abort_if($operation->kind === 'topup' && ! config('bounties.enabled'), 503, 'As recargas estão temporariamente pausadas.');
        $gateway = $this->requireGateway($operation->gateway);
        $locked = DB::transaction(function () use ($operation, $gateway): object {
            $wallet = $this->lockWallet($operation->cash_wallet_id);
            $locked = DB::table('cash_operations')->where('id', $operation->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'quoted' || ($locked->status === 'pending' && $locked->kind === 'topup')) {
                abort_unless($this->acceptsNewOperations($gateway), 503, 'O provedor da carteira está indisponível para novas operações.');
            }
            if ($locked->status === 'quoted') {
                abort_if(now()->subMinutes(15)->gte($locked->created_at), 409, 'Esta cotação venceu. Gere uma nova.');
                if ($locked->kind === 'withdrawal') {
                    abort_if($wallet->reversal_debt > 0, 409, 'Há uma pendência de recarga nesta carteira.');
                    abort_if($wallet->earned < $locked->units, 422, 'Saldo ganho insuficiente.');
                    $this->move($wallet, $locked->id, 'withdraw_reserved', ['earned' => -$locked->units, 'withdrawing' => $locked->units]);
                }
                $this->status($locked->id, 'pending');
                $locked->status = 'pending';
            }

            return $locked;
        }, 3);
        if ($locked->status !== 'pending') {
            return null;
        }
        if ($locked->kind === 'topup') {
            $quote = $this->amounts($locked);
            $url = $gateway->checkout($locked->id, $quote['gross'], route('cash.index'));
            abort_unless(filter_var($url, FILTER_VALIDATE_URL) && parse_url($url, PHP_URL_SCHEME) === 'https', 502);

            return $url;
        }

        $this->reconcileWithdrawal($gateway, $locked);

        return null;
    }

    public function reconcilePendingWithdrawals(?string $identity = null): int
    {
        $gateways = $this->gateways();
        if ($identity !== null) {
            $gateways = array_intersect_key($gateways, [$identity => true]);
        }
        if ($gateways === []) {
            return 0;
        }
        $cutoff = now()->subMinutes(5);
        $pending = DB::table('cash_operations')->whereIn('gateway', array_keys($gateways))
            ->where('kind', 'withdrawal')->where('is_manual', false)->where('status', 'pending')->where('updated_at', '<=', $cutoff);
        $operations = (clone $pending)->orderBy('updated_at')->orderBy('id')->limit(25)->get();
        $reconciled = 0;
        foreach ($operations as $operation) {
            $claimed = (clone $pending)->where('id', $operation->id)->update(['updated_at' => now()]);
            if ($claimed === 0) {
                continue;
            }
            try {
                $reconciled += (int) $this->reconcileWithdrawal($gateways[$operation->gateway], $operation);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $reconciled;
    }

    public function eligibleManualPayoutWallets(): Builder
    {
        $wallets = DB::table('cash_wallets');
        if (! app()->isProduction()) {
            return $wallets->whereRaw('1 = 0');
        }

        return $wallets->whereNotNull('cash_wallets.user_id')
            ->where('cash_wallets.earned', '>', 0)->where('cash_wallets.reversal_debt', 0)
            ->where(fn (Builder $query) => $query->whereIn('cash_wallets.gateway', array_keys($this->gateways()))
                ->orWhere('cash_wallets.gateway', 'like', 'stripe:live:acct%'))
            ->whereNotExists(fn (Builder $query) => $query->from('cash_operations')
                ->whereColumn('cash_operations.cash_wallet_id', 'cash_wallets.id')
                ->where('kind', 'withdrawal')->where('status', 'pending'));
    }

    public function reserveManualPayout(User $operator, int $walletId, int $units): void
    {
        DB::transaction(function () use ($operator, $walletId, $units): void {
            $wallet = $this->lockWallet($walletId);
            abort_unless($this->eligibleManualPayoutWallets()->where('cash_wallets.id', $walletId)->exists()
                && $units > 0 && $units === (int) $wallet->earned, 409,
                'O saldo disponível mudou ou esta carteira já tem um saque em andamento.');

            $rates = $this->rates();
            abort_unless($rates, 503, 'Configure a cotação e as taxas da carteira primeiro.');
            $rate = $rates['cents_per_cash'];
            $gross = intdiv($units * $rate, 100);
            $siteFee = $this->fee($gross, $rates['site_withdrawal_bps'], $rates['site_withdrawal_fixed']);
            abort_unless($gross > $siteFee, 422, 'O saldo não cobre a comissão de saque.');

            $id = (string) Str::uuid();
            $this->record($id, $wallet, 'withdrawal', 'pending', $units, [
                'gross' => $gross, 'provider_fee' => 0, 'site_fee' => $siteFee, 'net' => $gross - $siteFee, 'rate' => $rate,
            ], manualOperatorId: $operator->id);
            $this->move($wallet, $id, 'withdraw_reserved', ['earned' => -$units, 'withdrawing' => $units]);
        }, 3);
    }

    public function finishManualPayout(User $operator, string $id, ?string $reference): void
    {
        abort_unless(app()->isProduction(), 409, 'Repasses manuais são exclusivos do ambiente de produção.');
        $payout = DB::table('cash_operations')->where('id', $id)->where('is_manual', true)->firstOrFail();
        $paid = $reference !== null;
        $status = $paid ? 'complete' : 'failed';

        try {
            DB::transaction(function () use ($operator, $payout, $reference, $paid, $status): void {
                $wallet = $this->lockWallet($payout->cash_wallet_id);
                $current = DB::table('cash_operations')->where('id', $payout->id)->lockForUpdate()->firstOrFail();
                abort_unless((int) $current->manual_operator_id === $operator->id, 403,
                    'Somente o administrador que reservou este repasse pode registrá-lo ou cancelar a reserva.');
                if ($current->status === $status && $current->manual_pix_reference === $reference) {
                    return;
                }
                abort_unless($current->status === 'pending', 409, 'Este repasse já foi encerrado.');

                DB::table('cash_operations')->where('id', $current->id)->update([
                    'manual_pix_reference' => $reference, 'status' => $status, 'updated_at' => now(),
                ]);
                $this->move($wallet, $current->id, $paid ? 'withdraw_paid' : 'withdraw_failed', [
                    'earned' => $paid ? 0 : $current->units, 'withdrawing' => -$current->units,
                ]);
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            if (! $paid || ! DB::table('cash_operations')->where('manual_pix_reference', $reference)->where('id', '<>', $id)->exists()) {
                throw $exception;
            }
            abort(409, 'Este ID Pix já foi registrado para outro repasse.');
        }
    }

    private function reconcileWithdrawal(CashWalletGateway $gateway, object $operation): bool
    {
        $result = $gateway->withdraw($operation->id, $operation->recipient, $this->amounts($operation)['net']);
        abort_unless(in_array($result, ['pending', 'paid', 'failed'], true), 502);
        if ($result === 'pending') {
            return false;
        }

        return DB::transaction(function () use ($operation, $result): bool {
            $wallet = $this->lockWallet($operation->cash_wallet_id);
            $current = DB::table('cash_operations')->where('id', $operation->id)->lockForUpdate()->firstOrFail();
            if ($current->status !== 'pending') {
                return false;
            }
            $paid = $result === 'paid';
            $this->move($wallet, $current->id, $paid ? 'withdraw_paid' : 'withdraw_failed', [
                'earned' => $paid ? 0 : $current->units, 'withdrawing' => -$current->units,
            ]);
            $this->status($current->id, $paid ? 'complete' : 'failed');

            return true;
        }, 3);
    }

    public function confirmTopUp(Request $request, ?string $identity = null): void
    {
        $gateway = $identity === null ? $this->legacyGateway() : ($this->gateways()[$identity] ?? null);
        abort_unless($gateway, 503, 'O provedor da carteira está indisponível.');
        if ($event = $gateway->confirmedTopUp($request)) {
            $this->applyTopUp($event, $gateway);
        }
    }

    public function refreshTopUp(User $user, string $id): bool
    {
        $operation = $this->ownedOperation($user, $id);
        abort_unless($operation->kind === 'topup' && in_array($operation->status, ['pending', 'complete'], true), 409);
        if ($operation->status === 'complete') {
            return true;
        }
        $gateway = $this->requireGateway($operation->gateway);
        abort_unless($gateway instanceof CashTopUpLookup, 409, 'O provedor não oferece consulta de recargas.');
        $event = $gateway->settledTopUp($id);
        if ($event === null) {
            return false;
        }
        abort_unless($event['operation'] === $id, 502);
        $this->applyTopUp($event, $gateway);

        return true;
    }

    private function applyTopUp(array $event, CashWalletGateway $gateway): void
    {
        $reversed = $event['reversed_cents'] ?? 0;
        abort_unless(Str::isUuid($event['operation']) && $event['currency'] === 'BRL'
            && filled($event['reference']) && strlen($event['reference']) <= 140
            && is_int($reversed) && $reversed >= 0 && $reversed <= $event['amount_cents'], 422);
        $operation = DB::table('cash_operations')->where('id', $event['operation'])->where('kind', 'topup')->firstOrFail();
        DB::transaction(function () use ($operation, $event, $gateway, $reversed): void {
            $wallet = $this->lockWallet($operation->cash_wallet_id);
            $locked = DB::table('cash_operations')->where('id', $operation->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->gateway === $gateway->identifier() && $this->amounts($locked)['gross'] === $event['amount_cents']
                && ($locked->provider_reference === null || $locked->provider_reference === $event['reference']), 409);
            abort_unless(in_array($locked->status, ['pending', 'complete'], true), 409);
            if ($locked->status === 'pending') {
                DB::table('cash_operations')->where('id', $locked->id)->update([
                    'provider_reference' => $event['reference'], 'status' => 'complete', 'updated_at' => now(),
                ]);
                $unreversedUnits = $locked->units - intdiv($locked->units * $reversed, $event['amount_cents']);
                $this->creditPurchased($wallet, $locked->id, 'topup', $unreversedUnits);
                DB::table('cash_operations')->where('id', $locked->id)->update(['reversed_cents' => $reversed]);

                if ($reversed > 0) {
                    $this->recordReversal($wallet, $locked, $reversed, 0, $locked->units - $unreversedUnits);
                }

                return;
            }
            if ($reversed > $locked->reversed_cents) {
                $gross = $event['amount_cents'];
                $units = intdiv($locked->units * $reversed, $gross) - intdiv($locked->units * $locked->reversed_cents, $gross);
                $removed = min($wallet->purchased, $units);
                $this->recordReversal($wallet, $locked, $reversed, $removed, $units, $units - $removed);
                DB::table('cash_operations')->where('id', $locked->id)->update(['reversed_cents' => $reversed, 'updated_at' => now()]);
            }
        }, 3);
    }

    public function reserve(TranslationBounty $bounty, User $user, string $id, int $units): void
    {
        DB::transaction(function () use ($bounty, $user, $id, $units): void {
            $locked = TranslationBounty::query()->lockForUpdate()->findOrFail($bounty->id);
            abort_unless($locked->usesWallet() && $locked->acceptsSubmissions(), 409, 'O prazo de contribuição terminou.');
            $wallet = $this->lockWallet($this->wallet($user->id, $locked->payment_gateway)->id);
            $existing = DB::table('cash_operations')->where('id', $id)->first();
            if ($existing) {
                abort_unless((int) $existing->cash_wallet_id === $wallet->id && (int) $existing->translation_bounty_id === $locked->id
                    && $existing->kind === 'reservation' && (int) $existing->units === $units, 409);

                return;
            }
            abort_if($wallet->reversal_debt > 0, 409, 'Há uma pendência de recarga nesta carteira.');
            abort_if($wallet->purchased < $units, 422, 'Saldo comprado insuficiente.');
            $this->record($id, $wallet, 'reservation', 'reserved', $units, bounty: $locked);
            $this->move($wallet, $id, 'reserved', ['purchased' => -$units, 'reserved' => $units]);
            $locked->increment('reward_cash_units', $units);
        }, 3);
    }

    /** A chamada deve ocorrer na mesma transação que fecha o bounty, já bloqueado. */
    public function settle(TranslationBounty $bounty, ?User $winner): void
    {
        $operations = DB::table('cash_operations')->where('translation_bounty_id', $bounty->id)->where('status', 'reserved')
            ->orderBy('cash_wallet_id')->orderBy('id')->get();
        $winnerWallet = $winner ? $this->wallet($winner->id, $bounty->payment_gateway) : null;
        $ids = $operations->pluck('cash_wallet_id');
        if ($winnerWallet) {
            $ids->push($winnerWallet->id);
        }
        $wallets = DB::table('cash_wallets')->whereIn('id', $ids->unique())->orderBy('id')->lockForUpdate()->get();
        if ($winnerWallet) {
            $sponsors = $operations->pluck('cash_wallet_id');
            abort_if($wallets->contains(fn ($wallet) => $sponsors->contains($wallet->id) && $wallet->reversal_debt > 0),
                409, 'Há um aporte com pendência de recarga. A recompensa fica bloqueada até a regularização.');
        }
        foreach ($operations as $operation) {
            $wallet = $this->lockWallet($operation->cash_wallet_id);
            if ($winnerWallet) {
                $this->move($wallet, $operation->id, 'paid_to_winner', ['reserved' => -$operation->units]);
                $this->move($this->lockWallet($winnerWallet->id), $operation->id, 'reward_earned', ['earned' => $operation->units]);
            } else {
                $this->creditPurchased($wallet, $operation->id, 'reservation_returned', $operation->units, ['reserved' => -$operation->units]);
            }
            $this->status($operation->id, $winnerWallet ? 'complete' : 'returned');
        }
    }

    public function availableForBounty(?User $user, TranslationBounty $bounty): int
    {
        if (! $user || ! $bounty->usesWallet()) {
            return 0;
        }

        return (int) DB::table('cash_wallets')->where('user_id', $user->id)->where('gateway', $bounty->payment_gateway)->value('purchased');
    }

    public static function format(int $amount): string
    {
        return number_format(intdiv($amount, 100), 0, ',', '.').','.str_pad((string) ($amount % 100), 2, '0', STR_PAD_LEFT);
    }

    public function amounts(object $operation): array
    {
        return json_decode($operation->quote, true, flags: JSON_THROW_ON_ERROR);
    }

    private function fee(int $gross, int $bps, int $fixed): int
    {
        return intdiv($gross * $bps + 5000, 10000) + $fixed;
    }

    private function creditPurchased(object $wallet, string $operation, string $event, int $units, array $changes = []): void
    {
        $covered = min($wallet->reversal_debt, $units);
        $this->move($wallet, $operation, $event, $changes + ['purchased' => $units - $covered, 'reversal_debt' => -$covered]);
    }

    private function recordReversal(object $wallet, object $topup, int $cumulative, int $removed, int $units, int $debt = 0): void
    {
        $id = (string) Str::uuid();
        DB::table('cash_operations')->insert([
            'id' => $id, 'cash_wallet_id' => $wallet->id, 'gateway' => $wallet->gateway,
            'kind' => 'topup_reversal', 'status' => 'complete', 'units' => $units,
            'provider_reference' => $topup->id.':'.$cumulative, 'reversed_cents' => $cumulative - $topup->reversed_cents,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->move($wallet, $id, 'topup_reversed', array_filter(['purchased' => -$removed, 'reversal_debt' => $debt]));
    }

    private function requireGateway(string $identity): CashWalletGateway
    {
        $gateway = $this->gateways()[$identity] ?? null;
        abort_unless($gateway, 503, 'O provedor da carteira está indisponível.');

        return $gateway;
    }

    private function wallet(int $userId, string $gateway): object
    {
        DB::table('cash_wallets')->insertOrIgnore([
            'user_id' => $userId, 'gateway' => $gateway, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('cash_wallets')->where('user_id', $userId)->where('gateway', $gateway)->firstOrFail();
    }

    private function lockWallet(int $id): object
    {
        return DB::table('cash_wallets')->where('id', $id)->lockForUpdate()->firstOrFail();
    }

    private function record(string $id, object $wallet, string $kind, string $status, int $units, ?array $quote = null, ?TranslationBounty $bounty = null, ?string $recipient = null, ?int $manualOperatorId = null): void
    {
        DB::table('cash_operations')->insert([
            'id' => $id, 'cash_wallet_id' => $wallet->id, 'translation_bounty_id' => $bounty?->id, 'gateway' => $wallet->gateway,
            'kind' => $kind, 'status' => $status, 'units' => $units, 'quote' => $quote === null ? null : json_encode($quote, JSON_THROW_ON_ERROR),
            'recipient' => $recipient, 'is_manual' => $manualOperatorId !== null, 'manual_operator_id' => $manualOperatorId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function status(string $id, string $status): void
    {
        DB::table('cash_operations')->where('id', $id)->update(['status' => $status, 'updated_at' => now()]);
    }

    private function move(object $wallet, string $operation, string $event, array $changes): void
    {
        $updated = [];
        foreach ($changes as $bucket => $delta) {
            $updated[$bucket] = $wallet->$bucket + $delta;
            abort_if($updated[$bucket] < 0, 409, 'Não há saldo suficiente para esta operação.');
        }
        DB::table('cash_entries')->insert([
            'cash_wallet_id' => $wallet->id, 'cash_operation_id' => $operation, 'event' => $event,
            'changes' => json_encode($changes, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
        DB::table('cash_wallets')->where('id', $wallet->id)->update($updated + ['updated_at' => now()]);
    }
}
