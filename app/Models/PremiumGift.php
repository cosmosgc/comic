<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

class PremiumGift extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'paid_at' => 'datetime',
            'code_expires_at' => 'datetime',
            'redeemed_at' => 'datetime',
            'benefit_until' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function codeForBuyer(): ?string
    {
        return $this->paid_at && ! $this->redeemed_at && ! $this->revoked_at
            && $this->code_expires_at?->isFuture() && $this->code_secret
                ? Crypt::decryptString($this->code_secret)
                : null;
    }
}
