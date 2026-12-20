<?php
// 點一台公車：這條路線會經過哪些站、線型、這台車到每一站的時間
// bus_route.php?city=Taipei&route_id=TPE10132&route=307&direction=0&plate=EAL-0001
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once LIB_DIR . '/transit.php';

run_api(function () {
    $city = (string) param('city', '');
    $routeId = (string) param('route_id', '');
    $route = (string) param('route', '');
    if ((!isset(CITY_NAMES[$city]) && $city !== INTERCITY) || $routeId === '' || $route === '') {
        throw new AppError('要給 city、route_id、route', 400);
    }
    tdx_require();
    return bus_route($city, $routeId, $route, param_int('direction', 0, 0, 1), param('plate'));
});
