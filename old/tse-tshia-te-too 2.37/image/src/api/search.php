<?php
// 地點搜尋：search.php?q=公館&lat=25.0&lon=121.5&session=xxxx
// 資料庫裡的車站、站牌放前面；有 Google 金鑰的話接著放 Google 找到的地標、地址（還沒有座標，選了再用 place.php 拿）
// 加 geocode=1：沒有 Google 金鑰時改用 OpenStreetMap 查地址
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once LIB_DIR . '/places.php';
require_once LIB_DIR . '/gplaces.php';

run_api(function () {
    $q = trim((string) param('q', ''));
    $limit = param_int('limit', 8, 1, 20);
    if ($q === '') {
        return ['places' => []];
    }
    // 參考點：另一端已經選好的地點（near_lat/near_lon）優先，沒有就用地圖中心（lat/lon）
    $refLat = param_float('near_lat') ?? param_float('lat');
    $refLon = param_float('near_lon') ?? param_float('lon');
    $stations = db_ready() ? search_places($q, max($limit, 10), $refLat, $refLon) : [];
    $source = db_ready() ? 'mariadb' : null;
    if (GOOGLE_PLACES) {
        $google = [];
        $warning = null;
        try {
            $google = gplaces_autocomplete($q, param_float('lat'), param_float('lon'), substr((string) param('session', ''), 0, 64), 5);
        } catch (AppError $e) {
            $warning = $e->getMessage();
        }
        // 車站在前面（至少 6 個，不讓 Google 的地點把同名的捷運站擠掉：驗收單 P1「北車」沒有北捷），Google 最多 4 個接在後面
        $keep = array_slice($stations, 0, max(6, $limit - count($google)));
        return ['places' => array_merge($keep, array_slice($google, 0, 4)), 'source' => $source,
            'google' => true, 'warning' => $warning];
    }
    if (param('geocode')) {  // 按 Enter：查地址、地標（OpenStreetMap），車站放後面
        $found = geocode($q, $limit);
        return ['places' => array_slice(array_merge($found, $stations), 0, $limit), 'source' => 'nominatim'];
    }
    return ['places' => array_slice($stations, 0, $limit), 'source' => $source];
});
