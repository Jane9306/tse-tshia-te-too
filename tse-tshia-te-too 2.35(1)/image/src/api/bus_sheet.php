<?php
// 公車整條路線的即時動態（兩個方向、每站幾分鐘到站、公車在哪一站）
// bus_sheet.php?city=Taipei&route=307&route_id=TPE10132
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once LIB_DIR . '/sheets.php';

run_api(function () {
    $city = (string) param('city', '');
    $route = trim((string) param('route', ''));
    if ($route === '' || ($city !== 'InterCity' && !isset(CITY_NAMES[$city]))) {
        throw new AppError('要給 city（縣市）和 route（路線名稱）', 400);
    }
    // stop：上車站名稱（從規劃結果點進來時用來判斷是哪個縣市的同名路線）
    return bus_sheet($city, (string) param('route_id', ''), $route, mb_substr(trim((string) param('stop', '')), 0, 40));
});
