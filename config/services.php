<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'telnyx' => [
        'api_key' => env('TELNYX_API_KEY'),
        'api_base_url' => env(
            'TELNYX_API_BASE_URL',
            'https://api.telnyx.com/v2'
        ),
        'whatsapp_enabled' => env(
            'TELNYX_WHATSAPP_ENABLED',
            false
        ),
        'phone_number' => env('TELNYX_PHONE_NUMBER'),
        'messaging_profile_id' => env(
            'TELNYX_MESSAGING_PROFILE_ID'
        ),
        'messaging_webhook_url' => env(
            'TELNYX_MESSAGING_WEBHOOK_URL'
        ),
    ],

    'whatsapp' => [
        'provider' => env('WHATSAPP_PROVIDER', 'meta_direct'),
        'meta_app_id' => env('WHATSAPP_META_APP_ID', env('META_APP_ID')),
        'embedded_signup_config_id' => env('WHATSAPP_EMBEDDED_SIGNUP_CONFIG_ID'),
        'embedded_signup_feature' => env('WHATSAPP_EMBEDDED_SIGNUP_FEATURE', 'app_only_install'),
        'embedded_signup_feature_type' => env('WHATSAPP_EMBEDDED_SIGNUP_FEATURE_TYPE', 'whatsapp_business_app_onboarding'),
        'embedded_signup_session_info_version' => env('WHATSAPP_EMBEDDED_SIGNUP_SESSION_INFO_VERSION', 3),
        'embedded_signup_callback_url' => env('WHATSAPP_EMBEDDED_SIGNUP_CALLBACK_URL'),
        'expected_phone' => env('WHATSAPP_EXPECTED_PHONE', '+44 20 7078 8885'),
        'expected_business_name' => env('WHATSAPP_EXPECTED_BUSINESS_NAME', 'Rao Rashid Hameed'),
        'expected_waba_name' => env('WHATSAPP_EXPECTED_WABA_NAME', 'R R Travels Limited'),
        'access_token' => env('WHATSAPP_ACCESS_TOKEN'),
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
        'business_account_id' => env('WHATSAPP_BUSINESS_ACCOUNT_ID'),
        'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),
        'app_secret' => env('WHATSAPP_APP_SECRET'),
        'graph_version' => env('WHATSAPP_GRAPH_VERSION', 'v22.0'),
        'send_enabled' => env('WHATSAPP_SEND_ENABLED', true),
        'reengagement_template_name' => env('WHATSAPP_REENGAGEMENT_TEMPLATE_NAME'),
        'template_language' => env('WHATSAPP_TEMPLATE_LANGUAGE', 'en_GB'),

        // WHATSAPP_TEMPLATE_LANGUAGE_MAP_V2
        'template_languages' => [
            'rr_travels_enquiry_no_reply_followup' => 'en',
            'rr_travels_enquiry_followup' => 'en',
            'rr_travels_gambia_agent_welcome' => 'en_GB',
            'rr_travels_lagos_agent_welcome' => 'en_GB',
            'rr_travels_meta_lead_welcome' => 'en_GB',
        ],
    ],

    '360dialog' => [
        'api_key' => env('WHATSAPP_360DIALOG_API_KEY'),
        'base_url' => env('WHATSAPP_360DIALOG_BASE_URL', 'https://waba-v2.360dialog.io'),
        'webhook_secret' => env('WHATSAPP_360DIALOG_WEBHOOK_SECRET'),
        'phone_number_id' => env('WHATSAPP_360DIALOG_PHONE_NUMBER_ID'),
        'waba_id' => env('WHATSAPP_360DIALOG_WABA_ID'),
    ],

    'socket_io' => [
        'internal_url' => env('SOCKET_IO_INTERNAL_URL', 'http://127.0.0.1:6001'),
        'internal_secret' => env('SOCKET_IO_INTERNAL_SECRET'),
    ],

    'openai' => [
        'api_key' => env('OPENAI_API_KEY'),
        'model' => env('OPENAI_MODEL', 'gpt-4.1-mini'),
    ],

    'google_sheet_leads' => [
        'csv_url' => env('GOOGLE_SHEET_LEADS_CSV_URL'),
        'sheet_id' => env('GOOGLE_SHEET_LEADS_SHEET_ID'),
        'range' => env('GOOGLE_SHEET_LEADS_RANGE', 'Sheet1!A:Z'),
        'service_account_json' => env('GOOGLE_SHEET_SERVICE_ACCOUNT_JSON'),
        'source' => env('GOOGLE_SHEET_LEADS_SOURCE', 'meta_lead_form'),
    ],

    'docusign' => [
        'enabled' => env('DOCUSIGN_ENABLED', false),
        'base_url' => env('DOCUSIGN_BASE_URL', 'https://demo.docusign.net/restapi'),
        'oauth_base_url' => env('DOCUSIGN_OAUTH_BASE_URL', 'https://account-d.docusign.com'),
        'account_id' => env('DOCUSIGN_ACCOUNT_ID'),
        'integration_key' => env('DOCUSIGN_INTEGRATION_KEY'),
        'user_id' => env('DOCUSIGN_USER_ID'),
        'private_key_path' => env('DOCUSIGN_PRIVATE_KEY_PATH'),
        'private_key' => env('DOCUSIGN_PRIVATE_KEY'),
        'webhook_secret' => env('DOCUSIGN_WEBHOOK_SECRET'),
    ],

    'stripe' => [
        'secret_key' => env('STRIPE_SECRET_KEY'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        'currency' => env('STRIPE_CURRENCY_DEFAULT', 'gbp'),
    ],
];
