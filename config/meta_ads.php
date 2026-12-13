<?php

return [
    'enabled' => env('META_ADS_ENABLED', true),
    'access_token' => env('META_ADS_ACCESS_TOKEN'),
    'account_id' => env('META_ADS_ACCOUNT_ID'),
    'graph_version' => env('META_ADS_GRAPH_VERSION', 'v26.0'),
    'timezone' => env('META_ADS_TIMEZONE', 'Europe/London'),
    'report_email' => env('META_ADS_REPORT_EMAIL'),

    'targets' => [
        'gambia' => [
            'id' => '120241315672820076',
            'label' => 'Gambia',
        ],
        'lagos' => [
            'id' => '120241596974100076',
            'label' => 'Lagos',
        ],
    ],
];
