<?php
// 車站即時看板：board.php?id=tra:1000、metro:TRTC:BL12、busgroup:公館@25.01,121.53、bike:TPE500101001
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once LIB_DIR . '/boards.php';

run_api(function () {
    $id = trim((string) param('id', ''));
    if ($id === '' || strlen($id) > 120) {
        throw new AppError('要給 id（站點代碼）', 400);
    }
    return place_board($id);
});
