<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BookingReceipt extends Model
{
    protected $fillable = [
        'booking_id',
        'customer_id',
        'receipt_no',
        'status',
        'pdf_path',
        'total_amount',
        'paid_amount',
        'balance_amount',
        'generation_error',
        'generated_at',
    ];

    protected function casts(): array
    {
        return [
            'total_amount' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'balance_amount' => 'decimal:2',
            'generated_at' => 'datetime',
        ];
    }
}
