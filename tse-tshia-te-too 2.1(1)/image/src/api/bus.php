<?php
// 公車即時位置：bus.php?city=Taipei&bbox=121.4,24.9,121.7,25.2
// 有給 bbox（地圖畫面範圍）的話，範圍內的公路客運也一起回傳
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once LIB_DIR . '/transit.php';
require_once LIB_DIR . '/trail.php';

run_api(function () {
    $city = (string) param('city', 'Taipei');
    if (!isset(CITY_NAMES[$city]) && $city !== INTERCITY) {
        throw new AppError('不認得的縣市', 400);
    }
    if (!open_bus_enabled($city)) {
        tdx_require();
    }
    $fc = bus_positions($city);
    foreach ($fc['features'] as &$f) {
        $f['properties']['city'] ??= $city;
    }
    unset($f);
    trail_record($city, $fc);  // 順便記下 GPS 軌跡（資料庫）
    $bbox = array_map('floatval', explode(',', (string) param('bbox', '')));
    if ($city !== INTERCITY && count($bbox) === 4 && DB_INTERCITY) {
        try {
            [$w, $s, $e, $n] = $bbox;
            foreach (bus_positions(INTERCITY)['features'] as $f) {
                [$lon, $lat] = $f['geometry']['coordinates'];
                if ($lon >= $w && $lon <= $e && $lat >= $s && $lat <= $n) {
                    $f['properties']['intercity'] = true;
                    $fc['features'][] = $f;
                }
            }
        } catch (AppError $e) {
            $fc['warnings'][] = '公路客運：' . $e->getMessage();
        }
    }
    return $fc;
});
