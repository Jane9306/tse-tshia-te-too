<?php
// 公車即時位置：bus.php?city=Taipei
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once LIB_DIR . '/transit.php';
require_once LIB_DIR . '/trail.php';

run_api(function () {
    $city = (string) param('city', 'Taipei');
    if (!isset(CITY_NAMES[$city])) {
        throw new AppError('不認得的縣市', 400);
    }
    if (!open_bus_enabled($city)) {
        tdx_require();
    }
    $fc = bus_positions($city);
    trail_record($city, $fc);  // 順便記下 GPS 軌跡（資料庫）
    return $fc;
});
