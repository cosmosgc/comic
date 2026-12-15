<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BountySubmission extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['pages' => 'array', 'submitted_at' => 'datetime'];
    }

    public function bounty(): BelongsTo
    {
        return $this->belongsTo(TranslationBounty::class, 'translation_bounty_id');
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            'review' => 'Em revisão',
            'changes' => 'Correções solicitadas',
            'rejected' => 'Rejeitada',
            'approved' => 'Aprovada',
            'closed' => 'Encerrada',
            default => 'Envio incompleto',
        };
    }
}
