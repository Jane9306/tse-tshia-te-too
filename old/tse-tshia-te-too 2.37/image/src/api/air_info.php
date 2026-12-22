<?php
// 航空資料庫（r12）：
//   air_info.php?flight=CI100   → 定期班表（今天有沒有飛、起降時間、星期、期間、機型、共用班號）＋航空公司
//   air_info.php?airport=TSA    → 機場資料＋今天定期班表的航點（飛往哪裡、各幾班）
//   air_info.php?type=B77W      → 機型（名稱、製造商、尾流等級、機身）
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once LIB_DIR . '/air_db.php';

run_api(function () {
    if (($q = trim((string) param('flight', ''))) !== '') {
        $p = flight_number_parts(mb_substr($q, 0, 12));
        if (!$p) {
            throw new AppError('航班號格式看不懂（例如 CI100、BR 198）', 400);
        }
        return ['flight' => $p[0] . $p[1], 'airline' => air_airline($p[0]), 'schedules' => air_flight_schedules($p[0], $p[1])];
    }
    if (($a = strtoupper(trim((string) param('airport', '')))) !== '') {
        if (!preg_match('/^[A-Z]{3}$/', $a)) {
            throw new AppError('機場代碼要三個英文字母（例如 TSA）', 400);
        }
        $info = db_query('SELECT * FROM air_airport WHERE iata = ?', [$a], true)[0] ?? null;
        return ['airport' => $info ?: ['iata' => $a, 'name_zh' => air_airport_name($a)], 'routes' => air_airport_routes($a)];
    }
    if (($t = trim((string) param('type', ''))) !== '') {
        $type = air_aircraft_type(mb_substr($t, 0, 4));
        if (!$type) {
            throw new AppError('機型資料庫裡沒有這個代碼', 404);
        }
        return ['type' => $type];
    }
    throw new AppError('要給 flight、airport 或 type', 400);
});
