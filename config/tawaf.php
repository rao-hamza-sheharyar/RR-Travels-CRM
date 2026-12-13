<?php

return [
    'enabled' => env('TAWAF_ENQUIRIES_ENABLED', false),

    'webhook_secret' => env('TAWAF_WEBHOOK_SECRET'),

    'google_sheet_id' => env('TAWAF_GOOGLE_SHEET_ID'),

    'google_sheet_tab' => env(
        'TAWAF_GOOGLE_SHEET_TAB',
        'Tawaf Tour Leads'
    ),

    'google_service_account_json' => env(
        'TAWAF_GOOGLE_SERVICE_ACCOUNT_JSON'
    ),

    'sheet_sync_enabled' => env(
        'TAWAF_SHEET_SYNC_ENABLED',
        false
    ),
];
