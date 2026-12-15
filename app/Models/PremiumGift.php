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

    public function issueCode(): void
    {
        $code = strtoupper(bin2hex(random_bytes(16)));
        $this->code_hash = hash('sha256', $code);
        $this->code_secret = Crypt::encryptString($code);
        $this->paid_at = now();
        $this->code_expires_at = now()->addYear();
        $this->save();
    }

    /** Executar com o presente bloqueado na mesma transação. */
    public function revoke(): void
    {
        if ($this->revoked_at) {
            return;
        }

        $this->forceFill(['revoked_at' => now(), 'code_secret' => null])->save();
        if ($this->recipient_id && ($recipient = User::query()->lockForUpdate()->find($this->recipient_id))) {
            $recipient->premium_gift_expires_at = static::query()
                ->where('recipient_id', $recipient->id)->whereNull('revoked_at')
                ->where('benefit_until', '>', now())->max('benefit_until');
            $recipient->save();
        }
    }
}
