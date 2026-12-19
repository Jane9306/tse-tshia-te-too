<?php
// 附近站點：nearby.php?lat=25.0147&lon=121.5343&radius=500&kinds=metro,bus
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once LIB_DIR . '/places.php';

run_api(function () {
    $lat = param_float('lat', null, 20, 27);
    $lon = param_float('lon', null, 117, 124);
    if ($lat === null || $lon === null) {
        throw new AppError('要給 lat、lon', 400);
    }
    $kinds = param('kinds') ? array_values(array_intersect(explode(',', param('kinds')), STATION_KINDS)) : null;
    return ['places' => nearby_places($lat, $lon, param_float('radius', 500, 50, 3000), $kinds, param_int('limit', 30, 1, 100))];
});
