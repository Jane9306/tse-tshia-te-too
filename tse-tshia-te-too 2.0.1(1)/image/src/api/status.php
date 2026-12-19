<?php
// 哪些資料來源設定好了、資料庫建到哪裡、今天呼叫 TDX 幾次
require_once __DIR__ . '/../../lib/bootstrap.php';

run_api(function () {
    $counts = null;
    if (db()) {
        $counts = [];
        foreach (['tra_station', 'thsr_station', 'metro_station', 'bus_route', 'bus_stop', 'bike_station', 'transfer_hub', 'place'] as $t) {
            $rows = db_query("SELECT COUNT(*) AS n FROM $t");
            $counts[$t] = $rows ? (int) $rows[0]['n'] : null;
        }
    }
    return [
        'tdx' => tdx_configured(),
        'tdx_rate_per_minute' => tdx_limit(),
        'tdx_keys' => count(TDX_KEYS),
        'tdx_usage' => tdx_usage(),
        'trtc' => TRTC_USERNAME !== '' && TRTC_PASSWORD !== '',
        'google' => GOOGLE_MAPS_API_KEY !== '' && GOOGLE_ROUTES,
        'city_bus_open' => CITY_BUS_OPEN,
        'database' => ['connected' => db() !== null, 'tables' => $counts, 'seed' => state_read('seed')],
    ];
});
