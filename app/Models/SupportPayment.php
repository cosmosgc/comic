<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SupportPayment extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['paid_at' => 'datetime', 'refunded_at' => 'datetime'];
    }
}
