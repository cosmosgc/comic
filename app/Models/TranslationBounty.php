<?php

namespace App\Models;

use App\Services\CashWallet;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class TranslationBounty extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['deadline' => 'datetime'];
    }

    public function submissions(): HasMany
    {
        return $this->hasMany(BountySubmission::class);
    }

    public function recordDecision(string $decision, string $reason, ?User $actor = null, ?BountySubmission $submission = null): void
    {
        DB::table('bounty_decisions')->insert([
            'translation_bounty_id' => $this->id, 'bounty_submission_id' => $submission?->id, 'actor_id' => $actor?->id,
            'decision' => $decision, 'reason' => $reason, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function acceptsSubmissions(): bool
    {
        return $this->status === 'open' && $this->deadline->isFuture();
    }

    public function isCashReward(): bool
    {
        return $this->reward_type === 'brl';
    }

    public function usesWallet(): bool
    {
        return $this->reward_type === 'cash';
    }

    public function hasReward(): bool
    {
        return match ($this->reward_type) {
            'cash' => $this->reward_cash_units > 0,
            'brl' => $this->reward_cents > 0,
            default => $this->reward_points > 0,
        };
    }

    public function rewardLabel(): string
    {
        return match ($this->reward_type) {
            'cash' => CashWallet::format((int) $this->reward_cash_units).' '.config('cash.name'),
            'brl' => 'R$ '.CashWallet::format((int) $this->reward_cents),
            default => $this->reward_points.' pontos',
        };
    }

    public function rewardStatusLabel(): string
    {
        return match ($this->reward_status) {
            'delivered' => $this->isCashReward() ? 'Recompensa paga' : 'Recompensa entregue',
            'payout_pending' => 'Repasse pendente',
            'refundable' => 'Aportes disponíveis para devolução',
            'returned' => 'Contribuições devolvidas',
            default => $this->isCashReward() ? 'Aportes confirmados' : 'Reservados',
        };
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            'approved' => 'Tradução aprovada',
            'expired' => 'Expirado',
            'cancelled' => 'Cancelado',
            default => $this->acceptsSubmissions() ? 'Aberto' : 'Prazo encerrado',
        };
    }
}
