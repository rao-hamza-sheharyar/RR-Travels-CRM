<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ConversationSummary extends Model
{
    protected $fillable = [
        'conversation_id',
        'summary',
        'key_points',
        'next_action',
        'sentiment',
        'generated_at',
    ];

    protected function casts(): array
    {
        return [
            'key_points' => 'array',
            'generated_at' => 'datetime',
        ];
    }
}
