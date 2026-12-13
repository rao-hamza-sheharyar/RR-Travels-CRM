<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class WhatsappConversation extends Model
{
    protected $fillable = [
        'customer_id',
        'lead_id',
        'assigned_to',
        'customer_name',
        'name_source',
        'name_synced_at',
        'phone',
        'status',
        'priority',
        'notes',
        'labels',
        'unread_count',
        'last_message_at',
    ];

    protected function casts(): array
    {
        return [
            'labels' => 'array',
            'last_message_at' => 'datetime',
            'name_synced_at' => 'datetime',
        ];
    }

    public function messages(): HasMany
    {
        return $this->hasMany(WhatsappMessage::class, 'conversation_id');
    }

    public function latestMessage(): HasOne
    {
        return $this->hasOne(WhatsappMessage::class, 'conversation_id')->latestOfMany('created_at');
    }
}
