<?php

namespace App\Models;

use App\Services\WhatsappMessageOrdering;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Schema;

class WhatsappMessage extends Model
{
    protected $fillable = [
        'conversation_id',
        'whatsapp_message_id',
        'direction',
        'message_type',
        'body',
        'status',
        'payload',
        'created_by',
        'sent_by_name',
        'customer_number',
        'media_url',
        'media_id',
        'filename',
        'mime_type',
        'caption',
        'local_path',
        'whatsapp_timestamp',
        'sent_at',
        'canonical_order_at',
        'canonical_order_sequence',
        'read_at',
        'seen_at',
        'template_name',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'whatsapp_timestamp' => 'datetime',
            'sent_at' => 'datetime',
            'canonical_order_at' => 'datetime',
            'read_at' => 'datetime',
            'seen_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (WhatsappMessage $message): void {
            if (! Schema::hasColumn('whatsapp_messages', 'canonical_order_at')) {
                return;
            }

            $message->canonical_order_at = WhatsappMessageOrdering::calculatedAt($message);
            if (Schema::hasColumn('whatsapp_messages', 'canonical_order_sequence')) {
                $message->canonical_order_sequence = $message->canonical_order_sequence ?: ($message->id ?: 0);
            }
        });

        static::created(function (WhatsappMessage $message): void {
            if (! Schema::hasColumn('whatsapp_messages', 'canonical_order_at')) {
                return;
            }

            if (! $message->canonical_order_at || ! $message->canonical_order_sequence) {
                $message->forceFill([
                    'canonical_order_at' => WhatsappMessageOrdering::calculatedAt($message),
                    'canonical_order_sequence' => $message->canonical_order_sequence ?: $message->id,
                ])->saveQuietly();
            }
        });
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(WhatsappConversation::class, 'conversation_id');
    }

    public function reactions(): HasMany
    {
        return $this->hasMany(WhatsappMessageReaction::class, 'message_id');
    }
}
