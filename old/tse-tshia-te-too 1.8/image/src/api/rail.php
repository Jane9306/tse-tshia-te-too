<?php
// 臺鐵、高鐵列車推算位置：rail.php?system=tra 或 rail.php?system=thsr
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once LIB_DIR . '/rail.php';

run_api(function () {
    $system = (string) param('system', 'tra');
    if (!isset(RAIL_SYSTEMS[$system])) {
        throw new AppError('system 只能是 tra 或 thsr', 400);
    }
    return rail_positions($system);
});
