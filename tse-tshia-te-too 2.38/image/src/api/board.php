<?php
// 車站即時看板：board.php?id=tra:1000、metro:TRTC:BL12、busgroup:公館@25.01,121.53、bike:TPE500101001
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once LIB_DIR . '/boards.php';

run_api(function () {
    $id = trim((string) param('id', ''));
    if ($id === '' || strlen($id) > 120) {
        throw new AppError('要給 id（站點代碼）', 400);
    }
    // 從路線頁點站牌：一起給站名、位置（資料庫裡找不到這個站牌代碼時，用站名、位置找同一站）
    $hint = null;
    if (param('name') !== null && param_float('lat') !== null && param_float('lon') !== null) {
        $hint = ['name' => mb_substr((string) param('name'), 0, 40), 'lat' => param_float('lat'), 'lon' => param_float('lon')];
    }
    return place_board($id, $hint);
});
