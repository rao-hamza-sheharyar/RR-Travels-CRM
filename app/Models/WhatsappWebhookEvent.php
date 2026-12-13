<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsappWebhookEvent extends Model
{
    protected $fillable = [
        'event_type',
        'provider',
        'raw_event_type',
        'whatsapp_message_id',
        'conversation_id',
        'status',
        'payload',
        'processing_error',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'processed_at' => 'datetime',
        ];
    }
}
