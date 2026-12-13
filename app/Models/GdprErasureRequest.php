<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GdprErasureRequest extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'result_summary' => 'array',
            'requested_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }
}
