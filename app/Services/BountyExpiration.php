<?php

namespace App\Services;

use App\Models\TranslationBounty;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

class BountyExpiration
{
    public function __construct(private CashWallet $cash) {}

    public function expire(): int
    {
        return $this->expireMatching($this->due());
    }

    public function expireCashFor(User $user): void
    {
        $this->expireMatching($this->due()->where('reward_type', 'cash')
            ->whereExists(fn (QueryBuilder $query) => $query->selectRaw('1')->from('cash_operations')
                ->join('cash_wallets', 'cash_wallets.id', '=', 'cash_operations.cash_wallet_id')
                ->whereColumn('cash_operations.translation_bounty_id', 'translation_bounties.id')
                ->where('cash_operations.kind', 'reservation')->where('cash_operations.status', 'reserved')
                ->where('cash_wallets.user_id', $user->id)));
    }

    public function refreshCashBounty(TranslationBounty $bounty): void
    {
        if ($bounty->usesWallet() && $bounty->status === 'open' && ! $bounty->acceptsSubmissions()) {
            $this->settleWithoutWinner($bounty, 'expired', 'Prazo encerrado sem tradução aprovada.');
            $bounty->refresh();
        }
    }

    public function cancel(TranslationBounty $bounty, User $actor, string $reason): void
    {
        $this->settleWithoutWinner($bounty, 'cancelled', $reason, $actor);
    }

    private function due(): Builder
    {
        return TranslationBounty::query()->where('status', 'open')->where('deadline', '<=', now())
            ->where(fn ($query) => $query->whereIn('reward_type', ['brl', 'cash'])
                ->orWhereDoesntHave('submissions', fn ($submissions) => $submissions->where('status', 'review')));
    }

    private function expireMatching(Builder $query): int
    {
        $count = 0;
        $query->select('translation_bounties.id')->eachById(function (TranslationBounty $bounty) use (&$count): void {
            $count += (int) $this->settleWithoutWinner($bounty, 'expired', 'Prazo encerrado sem tradução aprovada.');
        });

        return $count;
    }

    private function settleWithoutWinner(TranslationBounty $bounty, string $status, string $reason, ?User $actor = null): bool
    {
        return DB::transaction(function () use ($bounty, $status, $reason, $actor): bool {
            $locked = TranslationBounty::query()->lockForUpdate()->findOrFail($bounty->id);
            if ($locked->status === $status) {
                return false;
            }
            abort_if($status === 'cancelled' && $locked->status !== 'open', 409);
            if ($locked->status !== 'open' || ($status === 'expired' &&
                ($locked->deadline->isFuture() || (! $locked->isCashReward() && ! $locked->usesWallet()
                    && $locked->submissions()->where('status', 'review')->exists())))) {
                return false;
            }
            $contributions = DB::table('bounty_contributions')->where('translation_bounty_id', $locked->id)->where('status', 'reserved');
            $contributors = (clone $contributions)->whereNotNull('user_id')
                ->selectRaw('user_id, SUM(points) as points')->groupBy('user_id')->orderBy('user_id')->get();
            foreach ($contributors as $contributor) {
                User::query()->whereKey($contributor->user_id)->increment('bounty_point_adjustment', $contributor->points);
            }
            $contributions->update(['status' => 'returned', 'updated_at' => now()]);
            if ($locked->usesWallet()) {
                $this->cash->settle($locked, null);
            }
            $locked->submissions()->whereIn('status', ['review', 'draft', 'changes'])->update(['status' => 'closed']);
            $refundsPending = $locked->isCashReward() && DB::table('bounty_payments')->where('translation_bounty_id', $locked->id)
                ->whereIn('status', ['confirmed', 'refundable', 'refunding'])->exists();
            $locked->update(['status' => $status, 'reward_status' => $refundsPending ? 'refundable' : 'returned', 'closing_reason' => $reason]);
            $locked->recordDecision($status, $reason, $actor);

            return true;
        }, 3);
    }
}
