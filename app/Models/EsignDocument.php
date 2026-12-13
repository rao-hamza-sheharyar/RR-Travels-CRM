<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EsignDocument extends Model
{
    protected $guarded = [];

    public function attachments(): HasMany
    {
        return $this->hasMany(EsignDocumentAttachment::class);
    }

    protected function casts(): array
    {
        return [
            'provider_payload' => 'array',
            'sent_at' => 'datetime',
            'email_sent_at' => 'datetime',
            'last_email_attempt_at' => 'datetime',
            'completed_at' => 'datetime',
            'token_expires_at' => 'datetime',
        ];
    }
}