<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsappConnection extends Model
{
    protected $attributes = [
        'connection_type' => 'business_app_coexistence',
        'status' => 'pending',
        'is_active' => false,
        'coexistence_enabled' => false,
        'message_sync_enabled' => false,
    ];

    protected $fillable = [
        'connection_type',
        'status',
        'is_active',
        'waba_id',
        'phone_number_id',
        'business_id',
        'phone',
        'platform_type',
        'phone_status',
        'name_status',
        'quality_rating',
        'coexistence_enabled',
        'message_sync_enabled',
        'subscribed_apps_status',
        'access_token_reference',
        'last_error',
        'raw_meta_response',
        'last_webhook_at',
        'last_message_webhook_at',
        'last_account_update_webhook_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'coexistence_enabled' => 'boolean',
            'message_sync_enabled' => 'boolean',
            'raw_meta_response' => 'array',
            'last_webhook_at' => 'datetime',
            'last_message_webhook_at' => 'datetime',
            'last_account_update_webhook_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (WhatsappConnection $connection): void {
            $connection->active_slot = $connection->is_active ? 1 : null;
        });
    }
}
