<?php
// 船舶即時位置（TDX 航運）
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once LIB_DIR . '/ship.php';

run_api(function () {
    tdx_require();
    return ship_positions();
});
