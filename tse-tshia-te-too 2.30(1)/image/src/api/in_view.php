<?php
// 地圖畫面範圍內的車站：in_view.php?west=121.50&south=25.03&east=121.53&north=25.06&kinds=tra,metro,bus
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once LIB_DIR . '/places.php';

run_api(function () {
    $box = [];
    foreach (['west', 'south', 'east', 'north'] as $k) {
        $box[$k] = param_float($k);
        if ($box[$k] === null) {
            throw new AppError("要給 $k", 400);
        }
    }
    if ($box['east'] - $box['west'] > 1.5 || $box['north'] - $box['south'] > 1.5) {
        return ['places' => [], 'truncated' => true];  // 範圍太大：地圖要再拉近一點
    }
    $kinds = array_values(array_intersect(explode(',', (string) param('kinds', 'tra,thsr,metro,lightrail')), STATION_KINDS));
    return places_in_view($box['west'], $box['south'], $box['east'], $box['north'], $kinds);
});
