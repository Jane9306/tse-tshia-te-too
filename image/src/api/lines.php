<?php
// 地圖上的路線：臺鐵、高鐵，加上這個縣市附近的捷運、輕軌：lines.php?city=Taipei
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once LIB_DIR . '/rail.php';

run_api(function () {
    return rail_network(metro_operators_for(param('city', 'Taipei')));
});
