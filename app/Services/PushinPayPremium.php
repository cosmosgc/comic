<?php

namespace App\Services;

use App\Models\PremiumGift;
use App\Models\SupportPayment;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class PushinPayPremium
{
    public const DURATIONS = ['premium:monthly' => 30, 'premium:yearly' => 365];

    /** @return array<string, int> */
    public function offers(): array
    {
        if (! config('services.pushinpay.enabled') || config('premium.currency') !== 'BRL' || ! $this->hasCredentials()) {
            return [];
        }

        $offers = [];
        if (config('premium.enabled')) {
            foreach (['monthly', 'yearly'] as $plan) {
                $offers['premium:'.$plan] = StripeBilling::amountInCents($plan);
            }
            if (config('premium.gifts_enabled')) {
                foreach ([1, 3, 12] as $months) {
                    $offers['gift:'.$months] = StripeBilling::giftAmountInCents($months);
                }
            }
        }
        if (config('premium.donations_enabled')) {
            foreach (['small', 'medium', 'large'] as $option) {
                $offers['donation:'.$option] = StripeBilling::donationAmountInCents($option);
            }
        }

        return array_filter($offers, fn (int $amount): bool => $amount >= 50 && $amount <= 9999999);
    }

    public function start(User $buyer, string $webhookUrl, string $offer): string
    {
        $amount = $this->offers()[$offer] ?? null;
        abort_unless($amount, 404);
        $isAccessPass = isset(self::DURATIONS[$offer]);
        $offers = $isAccessPass ? array_keys(self::DURATIONS) : [$offer];

        $pending = $this->pendingPayment($buyer, $offers);
        if ($pending && Carbon::parse($pending->created_at)->lte(now()->subMinute())) {
            $status = $this->reconcile($pending->id, $buyer);
            if (in_array($status, ['pending', 'paid'], true)) {
                return $pending->id;
            }
        }

        return DB::transaction(function () use ($buyer, $webhookUrl, $offer, $amount, $isAccessPass, $offers): string {
            $user = User::query()->lockForUpdate()->findOrFail($buyer->id);
            abort_if($isAccessPass && $user->hasPremium(), 409, 'Seu Premium ainda está ativo.');

            if ($pending = $this->pendingPayment($user, $offers)) {
                return $pending->id;
            }

            $charge = $this->request(fn (PendingRequest $api): Response => $api->post('pix/cashIn', [
                'value' => $amount,
                'webhook_url' => $webhookUrl,
            ]));
            $id = $charge['id'] ?? null;
            $code = $charge['qr_code'] ?? null;
            $image = $charge['qr_code_base64'] ?? null;
            if (is_string($image) && ! str_contains($image, ':')) {
                $image = 'data:image/png;base64,'.$image;
            }
            abort_unless(is_string($id) && Str::isUuid($id) && ($charge['status'] ?? null) === 'created'
                && $this->sameAmount($charge['value'] ?? null, $amount)
                && is_string($code) && str_starts_with($code, '000201') && strlen($code) <= 2048
                && is_string($image) && strlen($image) <= 300000
                && preg_match('~\Adata:image/png;base64,[A-Za-z0-9+/]+={0,2}\z~', $image), 502,
                'A PushinPay retornou uma cobrança Pix inválida.');

            DB::table('premium_pix_payments')->insert([
                'id' => strtolower($id),
                'user_id' => $user->id,
                'livemode' => app()->isProduction(),
                'amount_cents' => $amount,
                'offer' => $offer,
                'status' => 'pending',
                'qr_code' => $code,
                'qr_image' => $image,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return strtolower($id);
        });
    }

    private function pendingPayment(User $user, array $offers): ?object
    {
        return $this->payments()->where('user_id', $user->id)->where('status', 'pending')
            ->whereIn('offer', $offers)->latest()->first();
    }

    public function ownedPayment(User $user, string $payment): object
    {
        return $this->payments()->where('user_id', $user->id)->where('id', strtolower($payment))->firstOrFail();
    }

    /** @return Collection<int, object> */
    public function recentPayments(User $user): Collection
    {
        return $this->payments()->where('user_id', $user->id)->latest()->limit(10)
            ->get(['id', 'amount_cents', 'status', 'created_at']);
    }

    public function reconcile(string $id, ?User $owner = null, ?string $eventStatus = null): ?string
    {
        $payment = $owner
            ? $this->ownedPayment($owner, $id)
            : $this->payments()->where('id', strtolower($id))->first();
        if (! $payment?->user_id) {
            return null;
        }

        if ($payment->status === 'refunded' || ($payment->status === 'paid' && $eventStatus === 'paid')) {
            return $payment->status;
        }

        $claimed = $this->payments()->where('id', $payment->id)
            ->where(fn (Builder $query) => $query->whereNull('provider_checked_at')
                ->orWhere('provider_checked_at', '<=', now()->subMinute()))
            ->update(['provider_checked_at' => now()]);
        if (! $claimed) {
            abort_if($eventStatus !== null, 503, 'Aguarde antes de consultar a transação novamente.', ['Retry-After' => '60']);

            return $payment->status;
        }

        $remote = $this->request(fn (PendingRequest $api): Response => $api->get('transactions/'.$payment->id));
        abort_unless(is_string($remote['id'] ?? null) && strtolower($remote['id']) === $payment->id
            && ($remote['payment_type'] ?? null) === 'pix'
            && $this->sameAmount($remote['value'] ?? null, (int) $payment->amount_cents), 502,
            'A transação consultada não corresponde a esta cobrança Pix.');

        return DB::transaction(function () use ($payment, $remote): ?string {
            $user = User::query()->lockForUpdate()->find($payment->user_id);
            if (! $user) {
                return null;
            }

            $current = $this->payments()->where('id', $payment->id)->firstOrFail();

            return $this->applyStatus($current, $user, $remote);
        }, 3);
    }

    private function applyStatus(object $payment, User $user, array $remote): string
    {
        if ($payment->status === 'refunded') {
            return 'refunded';
        }

        $status = match ($remote['status'] ?? null) {
            'paid' => 'paid',
            'refunded' => 'refunded',
            'canceled', 'cancelled' => $payment->status === 'paid' ? 'refunded' : 'expired',
            'expired' => 'expired',
            'created' => $payment->status === 'expired' || $this->expired($remote) ? 'expired' : 'pending',
            default => $payment->status,
        };
        if ($status === $payment->status || ($payment->status === 'paid' && $status !== 'refunded')) {
            return $payment->status;
        }

        $changes = ['status' => $status, 'updated_at' => now()];
        if ($status === 'paid') {
            $changes['paid_at'] = now();
        }
        if ($status !== 'pending') {
            $changes += ['qr_code' => null, 'qr_image' => null];
        }
        $this->payments()->where('id', $payment->id)->update($changes);

        if (in_array($status, ['paid', 'refunded'], true)) {
            $this->recordResult($payment, $user, $status === 'paid');
        }

        return $status;
    }

    private function recordResult(object $payment, User $user, bool $paid): void
    {
        if (str_starts_with($payment->offer, 'gift:')) {
            $gift = PremiumGift::query()->where('pushinpay_payment_id', $payment->id)->lockForUpdate()->first();
            if ($paid && ! $gift) {
                (new PremiumGift([
                    'pushinpay_payment_id' => $payment->id,
                    'buyer_id' => $user->id,
                    'months' => (int) substr($payment->offer, strlen('gift:')),
                    'amount_cents' => $payment->amount_cents,
                    'currency' => 'brl',
                ]))->issueCode();
            } elseif (! $paid) {
                $gift?->revoke();
            }

            return;
        }

        if ($paid) {
            SupportPayment::query()->create([
                'pushinpay_payment_id' => $payment->id,
                'user_id' => $user->id,
                'livemode' => $payment->livemode,
                'kind' => isset(self::DURATIONS[$payment->offer]) ? 'premium_pix' : 'donation',
                'amount_cents' => $payment->amount_cents,
                'currency' => 'brl',
                'paid_at' => now(),
            ]);
        } else {
            SupportPayment::query()->where('pushinpay_payment_id', $payment->id)->update(['refunded_at' => now()]);
        }

        if (isset(self::DURATIONS[$payment->offer])) {
            $this->updateAccess($user);
        }
    }

    private function updateAccess(User $user): void
    {
        $expiry = null;
        $payments = $this->payments()->where('user_id', $user->id)->where('status', 'paid')
            ->whereIn('offer', array_keys(self::DURATIONS))->orderBy('paid_at')->orderBy('id')->get(['paid_at', 'offer']);
        foreach ($payments as $payment) {
            $paidAt = Carbon::parse($payment->paid_at);
            $expiry = ($expiry === null || $paidAt->greaterThan($expiry) ? $paidAt : $expiry)->addDays(self::DURATIONS[$payment->offer]);
        }

        $user->forceFill(['premium_pix_expires_at' => $expiry])->save();
    }

    private function expired(array $remote): bool
    {
        $expiration = data_get($remote, 'pix_details.expiration_date');

        return is_string($expiration)
            && preg_match('/\A\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})?\z/', $expiration)
            && Carbon::parse($expiration, 'UTC')->isPast();
    }

    private function sameAmount(mixed $value, int $cents): bool
    {
        return $value === $cents || $value === (string) $cents;
    }

    private function payments(): Builder
    {
        return DB::table('premium_pix_payments')->where('livemode', app()->isProduction());
    }

    private function hasCredentials(): bool
    {
        return filled(config('services.pushinpay.token'))
            && strlen((string) config('services.pushinpay.webhook_secret')) >= 32;
    }

    private function request(callable $send): array
    {
        abort_unless($this->hasCredentials(), 503, 'A PushinPay está indisponível.');
        $baseUrl = app()->isProduction()
            ? 'https://api.pushinpay.com.br/api'
            : 'https://api-sandbox.pushinpay.com.br/api';

        try {
            $response = $send(Http::baseUrl($baseUrl)->withToken(config('services.pushinpay.token'))
                ->asJson()->acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(8));
        } catch (ConnectionException) {
            abort(502, 'Não foi possível consultar a PushinPay. Tente novamente em instantes.');
        }

        abort_unless($response->successful() && is_array($data = $response->json()), 502,
            'A PushinPay não conseguiu processar a solicitação. Tente novamente em instantes.');

        return $data;
    }
}
