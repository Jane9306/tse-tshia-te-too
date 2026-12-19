<?php
// 一班臺鐵、高鐵列車的停靠站和路線：train.php?system=tra&no=152
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once LIB_DIR . '/rail.php';

run_api(function () {
    $system = (string) param('system', 'tra');
    $no = trim((string) param('no', ''));
    if (!isset(RAIL_SYSTEMS[$system]) || $no === '') {
        throw new AppError('要給 system（tra 或 thsr）和 no（車次）', 400);
    }
    return rail_train($system, $no);
});
