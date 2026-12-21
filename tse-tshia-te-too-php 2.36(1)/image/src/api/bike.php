<?php
// YouBike 站點與即時車數：bike.php?city=Taipei
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once LIB_DIR . '/transit.php';

run_api(function () {
    $city = (string) param('city', 'Taipei');
    if (!isset(CITY_NAMES[$city])) {
        throw new AppError('不認得的縣市', 400);
    }
    tdx_require();
    // 雙北：臺北市、新北市的 YouBike 一起回傳
    $out = null;
    $failed = null;
    foreach (city_group($city) as $c) {
        try {
            $part = bike_stations($c);
        } catch (AppError $e) {
            $failed = $e;  // 雙北其中一個縣市讀不到：另一個照樣回傳
            continue;
        }
        if ($out === null) {
            $out = $part;
        } else {
            $out['features'] = array_merge($out['features'], $part['features']);
        }
    }
    if ($out === null) {
        throw $failed;
    }
    return $out;
});
