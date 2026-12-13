<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Booking extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return collect([
            'total_amount', 'paid_amount', 'ticket_cost', 'supplier_payable',
            'visa_supplier_payable',
            'visa_basic_cost', 'visa_tax_cost', 'visa_apc_cost', 'visa_safi_cost',
            'basic_cost', 'tax_cost', 'apc_cost', 'safi_cost',
            'additional_expenses', 'bank_fee', 'card_fee', 'apc_payable',
            'misc_fee', 'sale_price', 'passenger_flight_total',
            'passenger_hotel_total', 'passenger_cab_total', 'passenger_fee',
            'passenger_total',
        ])->mapWithKeys(fn (string $column): array => [$column => 'decimal:2'])->all();
    }
}
