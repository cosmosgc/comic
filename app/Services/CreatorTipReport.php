<?php

namespace App\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use stdClass;

class CreatorTipReport
{
    public function monthly(string $month, bool $livemode, ?int $creatorId = null): Builder
    {
        $start = Carbon::createFromFormat('!Y-m', $month, 'UTC');

        return DB::table('creator_tips')
            ->where('creator_tips.livemode', $livemode)
            ->where('creator_tips.paid_at', '>=', $start)
            ->where('creator_tips.paid_at', '<', $start->copy()->addMonth())
            ->when($creatorId !== null, fn (Builder $query) => $query->where('creator_tips.creator_id', $creatorId));
    }

    public function totals(string $month, bool $livemode, ?int $creatorId = null): stdClass
    {
        return $this->monthly($month, $livemode, $creatorId)->selectRaw('COUNT(*) as total, SUM(amount_cents) as gross,
            SUM(creator_net_cents) as initial_net, COUNT(creator_net_cents) as net_count,
            SUM(commission_cents) as commission, SUM(stripe_fee_cents) as stripe_fee,
            SUM(refunded_cents) as refunded, SUM(disputed_cents) as disputed,
            SUM(commission_refunded_cents) as commission_returned')->first();
    }

    /** @return array{totals: stdClass, tips: LengthAwarePaginator} */
    public function overview(string $month, bool $livemode, ?int $creatorId = null): array
    {
        $tips = $this->monthly($month, $livemode, $creatorId)
            ->leftJoin('users as payers', 'payers.id', '=', 'creator_tips.payer_id')
            ->leftJoin('users as creators', 'creators.id', '=', 'creator_tips.creator_id')
            ->select([
                'creator_tips.id', 'creator_tips.paid_at', 'creator_tips.amount_cents', 'creator_tips.creator_net_cents',
                'creator_tips.commission_cents', 'creator_tips.stripe_fee_cents', 'creator_tips.refunded_cents',
                'creator_tips.commission_refunded_cents', 'creator_tips.disputed_cents', 'creator_tips.dispute_status',
                'creators.name as creator_name',
            ])
            ->selectRaw("CASE
                WHEN creator_tips.guest_checkout_hash IS NOT NULL THEN COALESCE(creator_tips.guest_name, 'Visitante')
                ELSE COALESCE(payers.name, 'Conta removida')
            END as payer_name")
            ->orderByDesc('creator_tips.paid_at')->orderByDesc('creator_tips.id')->paginate(20)->withQueryString();

        return ['totals' => $this->totals($month, $livemode, $creatorId), 'tips' => $tips];
    }
}
