<?php
// 一個站點的資料：place.php?id=metro:TRTC:BL12
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once LIB_DIR . '/places.php';

run_api(function () {
    $place = get_place((string) param('id', ''));
    if (!$place) {
        throw new AppError('找不到這個站點', 404);
    }
    return $place;
});
