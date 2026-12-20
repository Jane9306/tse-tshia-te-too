<?php
// 公共自行車的歷史：bike_history.php?id=TPE500101001 → 平日／假日每半小時平均車數、沒車機率、等一下的預測
// bike_history.php?city=Taipei&hotspots=1 → 這個時段最容易沒車的站
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once LIB_DIR . '/transit.php';
require_once LIB_DIR . '/history.php';

run_api(function () {
    if (!db_ready()) {
        throw new AppError('資料庫還沒準備好', 503);
    }
    if (param('hotspots')) {
        $city = (string) param('city', 'Taipei');
        if (!isset(CITY_NAMES[$city])) {
            throw new AppError('不認得的縣市', 400);
        }
        $now = now_taipei();
        $wd = param_int('weekday', weekday($now), 0, 6);
        $slot = param_int('slot', time_slot($now), 0, 47);
        $list = [];
        foreach (city_group($city) as $c) {  // 雙北一起排
            $list = array_merge($list, bike_hotspots($c, $wd, $slot));
        }
        usort($list, fn($a, $b) => [$b['empty'], $a['avg']] <=> [$a['empty'], $b['avg']]);
        return ['city' => $city, 'weekday' => $wd, 'slot' => $slot, 'stations' => array_slice($list, 0, 15), 'recorder' => recorder_status()];
    }
    $id = (string) param('id', '');
    if (!preg_match('/^[A-Z]{3}\d{3,20}$/', $id)) {
        throw new AppError('要給 id（站點代碼）', 400);
    }
    return bike_profile($id);
});
