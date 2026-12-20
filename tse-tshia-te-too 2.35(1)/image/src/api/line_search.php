<?php
// 查路線：line_search.php?q=14&city=Taipei → 公車路線、捷運路線、火車車次、航班；q 空白 → 這個縣市的捷運路線
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once LIB_DIR . '/linesearch.php';

run_api(function () {
    $q = mb_substr(trim((string) param('q', '')), 0, 30);
    $city = (string) param('city', '');
    $busCity = (string) param('bus_city', '');
    return line_search($q, isset(CITY_NAMES[$city]) ? $city : null, 12,
        isset(CITY_NAMES[$busCity]) || $busCity === INTERCITY ? $busCity : null);
});
