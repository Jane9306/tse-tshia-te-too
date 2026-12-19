<?php
// 地點搜尋：search.php?q=公館
// 邊打字邊找資料庫裡的車站、站牌；加 geocode=1 改用 OpenStreetMap 查地標、地址
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once LIB_DIR . '/places.php';

run_api(function () {
    $q = trim((string) param('q', ''));
    $limit = param_int('limit', 8, 1, 20);
    if ($q === '') {
        return ['places' => []];
    }
    $source = db_ready() ? 'mariadb' : null;
    if (param('geocode')) {  // 按 Enter：查地址、地標（OpenStreetMap），車站放後面
        $found = geocode($q, $limit);
        return ['places' => array_slice(array_merge($found, search_places($q, $limit)), 0, $limit), 'source' => 'nominatim'];
    }
    return ['places' => search_places($q, $limit), 'source' => $source];
});
