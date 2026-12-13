<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Payment extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'booking_fee' => 'decimal:2',
            'amount_paid' => 'decimal:2',
        ];
    }
}
