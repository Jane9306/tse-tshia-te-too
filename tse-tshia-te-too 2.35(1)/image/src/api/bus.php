<?php
// 公車即時位置：bus.php?city=Taipei&bbox=121.4,24.9,121.7,25.2（臺北、新北合在一起：雙北）
// 有給 bbox（地圖畫面範圍）的話，範圍內的公路客運也一起回傳
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once LIB_DIR . '/transit.php';
require_once LIB_DIR . '/trail.php';

run_api(function () {
    $city = (string) param('city', 'Taipei');
    if (!isset(CITY_NAMES[$city]) && $city !== INTERCITY) {
        throw new AppError('不認得的縣市', 400);
    }
    // 雙北：臺北市、新北市的公車一起回傳（每台車的 city 是它真正的縣市，點進路線時用）
    $fc = ['type' => 'FeatureCollection', 'features' => []];
    $failed = null;
    foreach (city_group($city) as $c) {
        try {
            if (!open_bus_enabled($c)) {
                tdx_require();
            }
            $part = bus_positions($c);
        } catch (AppError $e) {
            if ($c === $city) {
                $failed = $e;
            } else {
                $fc['warnings'][] = (CITY_NAMES[$c] ?? $c) . '公車：' . $e->getMessage();
            }
            continue;
        }
        foreach ($part['features'] as &$f) {
            $f['properties']['city'] ??= $c;
        }
        unset($f);
        trail_record($c, $part);  // 順便記下 GPS 軌跡（資料庫）
        $fc['features'] = array_merge($fc['features'], $part['features']);
        foreach (array_diff_key($part, ['type' => 1, 'features' => 1, 'warnings' => 1]) as $k => $v) {
            $fc[$k] ??= $v;
        }
        foreach ($part['warnings'] ?? [] as $w) {
            $fc['warnings'][] = $w;
        }
    }
    if ($failed && !$fc['features']) {
        throw $failed;
    }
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
