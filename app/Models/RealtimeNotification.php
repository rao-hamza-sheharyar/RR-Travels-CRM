<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RealtimeNotification extends Model
{
    protected $fillable = [
        'user_id',
        'role',
        'event_key',
        'type',
        'title',
        'body',
        'link',
        'email_to',
        'email_sent_at',
        'email_error',
        'read_at',
    ];

    protected function casts(): array
    {
        return [
            'email_sent_at' => 'datetime',
            'read_at' => 'datetime',
        ];
    }
}
