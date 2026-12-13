<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomerTimelineEvent extends Model
{
    protected $fillable = [
        'customer_id',
        'lead_id',
        'user_id',
        'event_type',
        'title',
        'description',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
        ];
    }
}
