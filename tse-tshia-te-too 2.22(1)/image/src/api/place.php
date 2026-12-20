<?php
// 一個站點的資料：place.php?id=metro:TRTC:BL12；Google 的地點：place.php?id=gplace:ChIJ...&session=xxxx
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once LIB_DIR . '/places.php';
require_once LIB_DIR . '/gplaces.php';

run_api(function () {
    $id = (string) param('id', '');
    if (str_starts_with($id, 'gplace:')) {
        return gplaces_details(substr($id, 7), substr((string) param('session', ''), 0, 64));
    }
    $place = get_place($id);
    if (!$place) {
        throw new AppError('找不到這個站點', 404);
    }
    return $place;
});
