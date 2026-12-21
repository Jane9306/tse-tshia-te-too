<?php
// 一架飛機這一趟已飛過的軌跡：flight_track.php?icao24=8991a4
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once LIB_DIR . '/air.php';

run_api(fn() => flight_track(strtolower((string) param('icao24', ''))));
