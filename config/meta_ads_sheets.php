<?php

$defaultTabs = 'HARARE:0,Lagos Leads:833684341,GHANA 2026:1324859504,GAMBIA Leads:803521694,Tanzania:123429016,Johannesburg:240758312,Entebbe:1794814020,FNPL Lagos:620127023,FNPL Gambia:1320039069,LAGOS BNPL NOV 2026:300308430';
$tabs = [];

foreach (explode(',', (string) env('META_ADS_SHEET_TABS', $defaultTabs)) as $tab) {
    [$name, $gid] = array_pad(explode(':', trim($tab), 2), 2, null);
    if (filled($name) && filled($gid)) {
        $tabs[trim($name)] = trim($gid);
    }
}

return [
    'sheet_id' => env('META_ADS_SHEET_ID', '12Wp6PjvDMPE09KG26KMNQJ75G0p1XBQB3sqMjOh0ssc'),
    'tabs' => $tabs,
    'service_account_json' => env('META_ADS_GOOGLE_SERVICE_ACCOUNT_JSON', env('GOOGLE_SHEET_SERVICE_ACCOUNT_JSON')),
    'source' => 'meta_ads',
];
