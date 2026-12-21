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
    // 公開的狀態只給畫面需要的：有沒有設定 TDX、資料庫連得上嗎、建置進度。
    // 呼叫次數、金鑰組數、各來源錯誤細節只在後台（api/admin.php，要登入）看得到。
    $seed = state_read('seed') ?? [];
    return [
        'tdx' => tdx_configured(),
        'database' => ['connected' => db() !== null, 'tables' => $counts,
            'seed' => array_intersect_key($seed, array_flip(['state', 'done', 'total', 'step', 'finished']))],
    ];
});
