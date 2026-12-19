<?php
// 臺灣附近的飛機即時位置（OpenSky Network 的 ADS-B 資料）
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once LIB_DIR . '/air.php';

run_api(fn() => flight_positions());
