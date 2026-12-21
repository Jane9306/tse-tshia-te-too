<?php
// 歷史紀錄與預測：公共自行車（星期幾幾點容易沒車）、北捷車廂擁擠度（這時候通常多擠）
// 背景服務 tools/recorder.php 定時把即時資料記進資料庫；網站從統計表查「平常這個時候」的樣子
require_once __DIR__ . '/metro.php';  // 北捷 API（擁擠度）
require_once __DIR__ . '/bike_open.php';  // 雙北 YouBike 開放資料（不算 TDX 點數）
const HISTORY_KEEP_DAYS = 14;
// 只記 TDX 有公共自行車資料的縣市（就算 .env 寫了金門之類，也會自動略過）
define('RECORD_CITIES', array_values(array_intersect(
    list_env('RECORD_CITIES', 'Taipei,NewTaipei', array_values(array_intersect(array_keys(CITY_NAMES), BIKE_CITIES))), BIKE_CITIES)));
define('RECORD_BIKE_MINUTES', max(5, (int) env('RECORD_BIKE_MINUTES', '10')));
define('RECORD_CROWD_MINUTES', max(2, (int) env('RECORD_CROWD_MINUTES', '3')));

/** 半小時一格：0 = 00:00–00:30 … 47 */
function time_slot(DateTimeImmutable $t): int
{
    return intdiv((int) $t->format('G') * 60 + (int) $t->format('i'), 30);
}

/** 累計統計：有這一格就加上去，沒有就新增（MariaDB、SQLite 都能用的寫法） */
function stats_add(PDO $pdo, string $table, array $key, array $add, array $max = []): void
{
    $sets = array_map(fn($c) => "$c = $c + ?", array_keys($add));
    foreach (array_keys($max) as $c) {
        $sets[] = "$c = CASE WHEN $c < ? THEN ? ELSE $c END";
    }
    $where = implode(' AND ', array_map(fn($c) => "$c = ?", array_keys($key)));
    $params = array_values($add);
    foreach ($max as $v) {
        array_push($params, $v, $v);
    }
    $up = $pdo->prepare("UPDATE $table SET " . implode(', ', $sets) . " WHERE $where");
    $up->execute(array_merge($params, array_values($key)));
    if ($up->rowCount() === 0) {
        $cols = array_merge(array_keys($key), array_keys($add), array_keys($max));
        $pdo->prepare("INSERT INTO $table (" . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')')
            ->execute(array_merge(array_values($key), array_values($add), array_values($max)));
    }
}

/** 記一次某縣市所有公共自行車站的車數 */
function record_bike(string $city, ?DateTimeImmutable $now = null): int
{
    $pdo = db();
    if (!$pdo) {
        return 0;
    }
    $now = $now ?? now_taipei();
    // 雙北用市政府開放資料（不算 TDX 點數），其他縣市、或開放資料抓不到時用 TDX；用了哪個記在 BIKE_LAST_SOURCE（後台顯示）
    [$stations, $byUid, $source] = bike_record_snapshot($city);
    $GLOBALS['BIKE_LAST_SOURCE'][$city] = $source;
    $at = $now->setTime((int) $now->format('G'), intdiv((int) $now->format('i'), 5) * 5)->format('Y-m-d H:i:s');
    $wd = weekday($now);
    $slot = time_slot($now);
    $raw = [];
    $pdo->beginTransaction();
    foreach ($stations as $s) {
        $a = $byUid[$s['StationUID'] ?? ''] ?? null;
        if (!$a || !isset($a['AvailableRentBikes'])) {
            continue;
        }
        $rent = (int) $a['AvailableRentBikes'];
        $ret = (int) ($a['AvailableReturnBikes'] ?? 0);
        $raw[] = ['station_id' => $s['StationUID'], 'recorded_at' => $at, 'rent' => $rent, 'return_slots' => $ret];
        stats_add($pdo, 'bike_stats', ['station_id' => $s['StationUID'], 'weekday' => $wd, 'slot' => $slot],
            ['samples' => 1, 'sum_rent' => $rent, 'empty_count' => $rent === 0 ? 1 : 0, 'full_count' => $ret === 0 ? 1 : 0]);
    }
    db_save($pdo, 'bike_history', ['station_id', 'recorded_at', 'rent', 'return_slots'], $raw);
    $pdo->commit();
    return count($raw);
}

/** 記一次北捷車廂擁擠度 */
function record_crowd(?DateTimeImmutable $now = null): int
{
    $pdo = db();
    if (!$pdo || !trtc_enabled()) {
        return 0;
    }
    $now = $now ?? now_taipei();
    $rows = trtc_crowd();
    $at = $now->format('Y-m-d H:i:00');
    $wd = weekday($now);
    $slot = time_slot($now);
    $raw = [];
    $pdo->beginTransaction();
    foreach ($rows as $r) {
        $avg = array_sum($r['cars']) / count($r['cars']);
        $raw[$r['station'] . '|' . $r['cid']] = ['station_id' => $r['station'], 'cid' => $r['cid'], 'recorded_at' => $at, 'train' => $r['train'],
            'cars' => implode(',', $r['cars']), 'avg_level' => round($avg, 2)];
        stats_add($pdo, 'crowd_stats', ['station_id' => $r['station'], 'cid' => $r['cid'], 'weekday' => $wd, 'slot' => $slot],
            ['samples' => 1, 'sum_level' => round($avg, 2)], ['max_level' => max($r['cars'])]);
    }
    db_save($pdo, 'crowd_history', ['station_id', 'cid', 'recorded_at', 'train', 'cars', 'avg_level'], array_values($raw));
    $pdo->commit();
    return count($raw);
}

/** 刪掉 14 天以前的原始紀錄（統計表保留） */
function history_cleanup(?DateTimeImmutable $now = null): void
{
    $cut = ($now ?? now_taipei())->modify('-' . HISTORY_KEEP_DAYS . ' days')->format('Y-m-d H:i:s');
    foreach (['bike_history', 'crowd_history'] as $t) {
        db()?->prepare("DELETE FROM $t WHERE recorded_at < ?")->execute([$cut]);
    }
}

// ---------- 查詢：給網頁用 ----------
function weekday_group(int $wd): array
{
    return $wd >= 5 ? [5, 6] : [0, 1, 2, 3, 4];
}

/** 某站的一天：平日或假日，每半小時平均車數、沒車機率，加上「等一下」的預測 */
function bike_profile(string $uid, ?DateTimeImmutable $now = null): array
{
    $now = $now ?? now_taipei();
    $days = weekday_group(weekday($now));
    $in = implode(',', $days);
    $rows = db_query("SELECT slot, SUM(samples) AS n, SUM(sum_rent) AS r, SUM(empty_count) AS e FROM bike_stats
        WHERE station_id = ? AND weekday IN ($in) GROUP BY slot ORDER BY slot", [$uid]) ?? [];
    $slots = array_fill(0, 48, null);
    $samples = 0;
    foreach ($rows as $r) {
        $n = (int) $r['n'];
        $samples += $n;
        $slots[(int) $r['slot']] = ['avg' => round($r['r'] / $n, 1), 'empty' => round($r['e'] / $n, 2), 'n' => $n];
    }
    $slot = time_slot($now);
    $later = $slots[($slot + 1) % 48];
    return ['station_id' => $uid, 'day_type' => $days[0] >= 5 ? '假日' : '平日', 'slots' => $slots, 'now_slot' => $slot, 'samples' => $samples,
        'now' => $slots[$slot], 'next' => $later];
}

/** 某縣市某個時段最容易沒車的站 */
function bike_hotspots(string $city, int $weekday, int $slot, int $limit = 15): array
{
    $prefix = CITY_PREFIX[$city] ?? '???';
    $days = implode(',', weekday_group($weekday));
    $rows = db_query("SELECT st.station_id, st.name_zh, st.lat, st.lng, SUM(s.samples) AS n, SUM(s.empty_count) AS e, SUM(s.sum_rent) AS r
        FROM bike_stats s JOIN bike_station st ON st.station_id = s.station_id
        WHERE s.station_id LIKE ? AND s.weekday IN ($days) AND s.slot IN (?, ?, ?)
        GROUP BY st.station_id, st.name_zh, st.lat, st.lng HAVING SUM(s.samples) >= 3 AND SUM(s.empty_count) > 0
        ORDER BY SUM(s.empty_count) * 1.0 / SUM(s.samples) DESC, SUM(s.sum_rent) * 1.0 / SUM(s.samples) ASC LIMIT " . max(1, min(50, $limit)),
        ["$prefix%", ($slot + 47) % 48, $slot, ($slot + 1) % 48]) ?? [];
    return array_map(fn($r) => ['id' => $r['station_id'], 'name' => preg_replace('/^YouBike\d?\.?\d?_/u', '', $r['name_zh']), 'lat' => (float) $r['lat'],
        'lon' => (float) $r['lng'], 'empty' => round($r['e'] / $r['n'], 2), 'avg' => round($r['r'] / $r['n'], 1), 'samples' => (int) $r['n']], $rows);
}

/** 北捷：這些車站平常這個時候的擁擠度（[station|cid => 平均等級]） */
function crowd_typical(array $stations, ?DateTimeImmutable $now = null): array
{
    if (!$stations) {
        return [];
    }
    $now = $now ?? now_taipei();
    $days = implode(',', weekday_group(weekday($now)));
    $in = implode(',', array_fill(0, count($stations), '?'));
    $out = [];
    foreach (db_query("SELECT station_id, cid, SUM(samples) AS n, SUM(sum_level) AS l FROM crowd_stats
        WHERE station_id IN ($in) AND weekday IN ($days) AND slot = ? GROUP BY station_id, cid", array_merge($stations, [time_slot($now)]), true) ?? [] as $r) {
        if ((int) $r['n'] >= 2) {
            $out[$r['station_id'] . '|' . $r['cid']] = round($r['l'] / $r['n'], 1);
        }
    }
    return $out;
}

/** 背景記錄的狀態（後台、地圖分頁顯示） */
function recorder_status(): array
{
    $s = state_read('recorder') ?? [];
    $count = function (string $table) {
        $r = db_query("SELECT COUNT(*) AS n FROM $table", [], true);
        return $r ? (int) $r[0]['n'] : null;
    };
    return $s + ['bike_rows' => $count('bike_history'), 'bike_stats' => $count('bike_stats'), 'crowd_rows' => $count('crowd_history'),
        'crowd_stats' => $count('crowd_stats'), 'cities' => RECORD_CITIES,
        'names' => array_intersect_key(CITY_NAMES, $s['bike'] ?? [])];
}
