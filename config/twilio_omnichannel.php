<?php

return [
    'enabled' => env('TWILIO_OMNICHANNEL_ENABLED', false),
    'account_sid' => env('TWILIO_ACCOUNT_SID'),
    'auth_token' => env('TWILIO_AUTH_TOKEN'),
    'messaging_service_sid' => env('TWILIO_MESSAGING_SERVICE_SID'),
    'sms_from' => env('TWILIO_SMS_FROM'),
    'whatsapp_from' => env('TWILIO_WHATSAPP_FROM'),
    'voice_from' => env('TWILIO_VOICE_FROM'),
    'voice_twiml_url' => env('TWILIO_VOICE_TWIML_URL'),
    'status_callback_url' => env('TWILIO_STATUS_CALLBACK_URL'),
    'request_timeout' => env('TWILIO_REQUEST_TIMEOUT', 5),
    'sendgrid' => [
        'enabled' => env('SENDGRID_ENABLED', false),
        'api_key' => env('SENDGRID_API_KEY'),
        'from_email' => env('SENDGRID_FROM_EMAIL'),
        'event_webhook_secret' => env('SENDGRID_EVENT_WEBHOOK_SECRET'),
        'event_webhook_public_key' => env('SENDGRID_EVENT_WEBHOOK_PUBLIC_KEY'),
        'request_timeout' => env('SENDGRID_REQUEST_TIMEOUT', 5),
    ],
];
