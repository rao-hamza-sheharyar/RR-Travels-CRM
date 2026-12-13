<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CrmDraft extends Model
{
    protected $fillable = [
        'draft_batch_id', 'resource_type', 'resource_id', 'root_type', 'root_id',
        'lifecycle_status', 'drafted_at', 'drafted_by', 'draft_reason',
        'restored_at', 'restored_by',
    ];

    protected function casts(): array
    {
        return ['drafted_at' => 'datetime', 'restored_at' => 'datetime'];
    }

    public function draftedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'drafted_by');
    }
}
