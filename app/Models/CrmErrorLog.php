<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CrmErrorLog extends Model
{
    protected $fillable = [
        'user_id',
        'source',
        'level',
        'exception_class',
        'message',
        'method',
        'route',
        'url',
        'status_code',
        'ip_address',
        'browser',
        'stack_trace',
        'context',
        'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'context' => 'array',
            'resolved_at' => 'datetime',
        ];
    }
}
