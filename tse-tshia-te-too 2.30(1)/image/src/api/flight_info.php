<?php
// 一架飛機的機型、註冊編號、起降地：flight_info.php?icao24=8991a4&callsign=CAL100
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once LIB_DIR . '/air.php';

run_api(fn() => flight_info(strtolower((string) param('icao24', '')), strtoupper(trim((string) param('callsign', '')))));
