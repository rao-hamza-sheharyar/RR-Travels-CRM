<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BookingPaymentRow extends Model
{
    protected $guarded = [];

    protected $hidden = [
        'payment_reference',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'payment_date' => 'date:Y-m-d',
            'card_expiry_month' => 'integer',
            'card_expiry_year' => 'integer',
        ];
    }
}
