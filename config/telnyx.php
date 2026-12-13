<?php

return [
    'enabled' => env('TELNYX_ENABLED', false),
    'api_key' => env('TELNYX_API_KEY'),
    'public_key' => env('TELNYX_PUBLIC_KEY'),
    'phone_number' => env('TELNYX_PHONE_NUMBER'),
    'messaging_profile_id' => env('TELNYX_MESSAGING_PROFILE_ID'),
    'voice_connection_id' => env('TELNYX_VOICE_CONNECTION_ID'),
    'whatsapp_enabled' => env('TELNYX_WHATSAPP_ENABLED', false),
    'sms_enabled' => env('TELNYX_SMS_ENABLED', false),
    'voice_enabled' => env('TELNYX_VOICE_ENABLED', false),
    'request_timeout' => env('TELNYX_REQUEST_TIMEOUT', 10),
    'webhook_tolerance_seconds' => env('TELNYX_WEBHOOK_TOLERANCE_SECONDS', 300),
    'messaging_webhook_url' => env('TELNYX_MESSAGING_WEBHOOK_URL'),
    'voice_webhook_url' => env('TELNYX_VOICE_WEBHOOK_URL'),
    'voice_failover_webhook_url' => env('TELNYX_VOICE_FAILOVER_WEBHOOK_URL'),

    'contact_center' => [
        'enabled' => env('TELNYX_CONTACT_CENTER_ENABLED', false),
        'record_all_calls' => env('TELNYX_CONTACT_CENTER_RECORD_ALL_CALLS', false),
        'webrtc_connection_id' => env('TELNYX_WEBRTC_CONNECTION_ID'),
        'presence_ttl_seconds' => env('TELNYX_AGENT_PRESENCE_TTL_SECONDS', 90),
        'heartbeat_seconds' => env('TELNYX_AGENT_HEARTBEAT_SECONDS', 25),
        'parallel_ring_enabled' => env('TELNYX_PARALLEL_RING_ENABLED', true),
        'ring_group_max_agents' => env('TELNYX_RING_GROUP_MAX_AGENTS', 20),
        'ring_timeout_seconds' => env('TELNYX_RING_TIMEOUT_SECONDS', 25),
        'ring_roles' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('TELNYX_RING_GROUP_ROLES', 'Agent'))
        ))),
        'global_phone_enabled' => env('TELNYX_GLOBAL_PHONE_ENABLED', true),
        'voice' => env('TELNYX_CONTACT_CENTER_VOICE', 'female'),
        'language' => env('TELNYX_CONTACT_CENTER_LANGUAGE', 'en-GB'),
        'no_agent_message' => env(
            'TELNYX_NO_AGENT_MESSAGE',
            'Thank you for calling R R Travels Limited. All of our agents are currently busy. Please call again shortly or contact us on WhatsApp.'
        ),
        'webrtc_sdk_url' => env(
            'TELNYX_WEBRTC_SDK_URL',
            'https://unpkg.com/@telnyx/webrtc@2.25.8/lib/bundle.js'
        ),
        'webrtc_sdk_fallback_url' => env(
            'TELNYX_WEBRTC_SDK_FALLBACK_URL',
            'https://cdn.jsdelivr.net/npm/@telnyx/webrtc@2.25.8/lib/bundle.js'
        ),
    ],

    'recording' => [
        'enabled' => env('TELNYX_CALL_RECORDING_ENABLED', false),
        'customer_notice_enabled' => env('TELNYX_RECORDING_CUSTOMER_NOTICE_ENABLED', true),
        'customer_opt_out_digit' => env('TELNYX_RECORDING_OPT_OUT_DIGIT', '9'),
        'customer_notice_text' => env(
            'TELNYX_RECORDING_NOTICE_TEXT',
            'This call may be recorded by R R Travels Limited for booking accuracy, customer service quality, staff training and dispute handling. To continue without recording, press 9 now. Otherwise, please remain on the line.'
        ),
        'notice_version' => env('TELNYX_RECORDING_NOTICE_VERSION', '2026-07-22-v1'),
        'voice' => env('TELNYX_RECORDING_NOTICE_VOICE', 'female'),
        'language' => env('TELNYX_RECORDING_NOTICE_LANGUAGE', 'en-GB'),
        'notice_timeout_millis' => env('TELNYX_RECORDING_NOTICE_TIMEOUT_MILLIS', 5000),
        'format' => env('TELNYX_RECORDING_FORMAT', 'mp3'),
        'channels' => env('TELNYX_RECORDING_CHANNELS', 'dual'),
        'track' => env('TELNYX_RECORDING_TRACK', 'both'),
        'play_beep' => env('TELNYX_RECORDING_PLAY_BEEP', true),
        'max_length_seconds' => env('TELNYX_RECORDING_MAX_LENGTH_SECONDS', 14400),
        'retention_days' => env('TELNYX_RECORDING_RETENTION_DAYS', 90),
        'max_download_bytes' => env('TELNYX_RECORDING_MAX_DOWNLOAD_BYTES', 524288000),
        'download_timeout_seconds' => env('TELNYX_RECORDING_DOWNLOAD_TIMEOUT_SECONDS', 120),
        'allowed_download_hosts' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env(
                'TELNYX_RECORDING_ALLOWED_DOWNLOAD_HOSTS',
                'amazonaws.com,telnyx.com,storage.googleapis.com,blob.core.windows.net'
            ))
        ))),
        'encryption_key' => env('TELNYX_RECORDING_ENCRYPTION_KEY'),
        'storage_disk' => env('TELNYX_RECORDING_STORAGE_DISK', 'local'),
        'delete_provider_copy_after_download' => env('TELNYX_DELETE_PROVIDER_RECORDING_AFTER_DOWNLOAD', false),
        'recording_webhook_url' => env('TELNYX_RECORDING_WEBHOOK_URL'),
    ],
];
