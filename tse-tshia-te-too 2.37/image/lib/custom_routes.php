<?php
// 使用者自訂路線：一段一段自己組（YouBike、公車、捷運），存進資料庫，附近要去同一個地方的人也看得到。
//
// 只存「搭法」：每一段是哪條路線、從哪站到哪站（都從資料庫的站點、路線挑，不能自己打字），
// 不存是誰；author 是瀏覽器亂數的雜湊，只用來限制次數、讓本人刪除。後台可以隱藏、刪除。
//
// 時間是估算的：公車每站約 75 秒、捷運用 TDX 的站間行駛時間、YouBike 以時速 13 公里計，
// 中間換車自動加走路（同一個轉乘站區用官方轉乘時間）。即時到站在導航時另外查。

require_once __DIR__ . '/geo.php';

const CUSTOM_MAX_LEGS = 6;
const CUSTOM_NEAR_DEG = 0.0065;      // 起訖點相差約 700 公尺內，都算「同一趟」
const CUSTOM_SAVES_PER_DAY = 30;     // 同一個瀏覽器一天最多存幾條
const CUSTOM_WALK_MPS = 1.2;         // 走路（含紅綠燈）約每秒 1.2 公尺
const CUSTOM_BIKE_MPS = 3.6;         // YouBike 約時速 13 公里
const CUSTOM_BUS_STOP_SEC = 75;      // 公車每一站約 75 秒（含停靠）
const CUSTOM_METRO_DWELL = 25;       // 捷運每站停靠秒數（TDX 沒給的時候）

/** 第一次用到時建資料表（舊的資料庫不用重建，也不用重新下載資料） */
function custom_routes_ensure(): bool
{
    static $done = false;
    $pdo = db();
    if (!$pdo) {
        return false;
    }
    if ($done) {
        return true;
    }
    $double = db_is_sqlite() ? 'REAL' : 'DOUBLE';
    $tail = db_is_sqlite() ? '' : ' ENGINE = InnoDB DEFAULT CHARSET = utf8mb4';
    $pdo->exec("CREATE TABLE IF NOT EXISTS custom_route (
        route_id     VARCHAR(12) NOT NULL,
        origin_name  VARCHAR(60) NOT NULL,
        origin_lat   $double NOT NULL,
        origin_lng   $double NOT NULL,
        dest_name    VARCHAR(60) NOT NULL,
        dest_lat     $double NOT NULL,
        dest_lng     $double NOT NULL,
        signature    VARCHAR(255) NOT NULL,
        summary      TEXT NOT NULL,
        est_minutes  INT NOT NULL DEFAULT 0,
        times_saved  INT NOT NULL DEFAULT 1,
        times_used   INT NOT NULL DEFAULT 0,
        hidden       TINYINT NOT NULL DEFAULT 0,
        author       VARCHAR(16) NOT NULL,
        created_at   DATETIME NOT NULL,
        last_used    DATETIME,
        PRIMARY KEY (route_id)
    )$tail");
    $pdo->exec("CREATE TABLE IF NOT EXISTS custom_route_leg (
        route_id   VARCHAR(12) NOT NULL,
        seq        INT NOT NULL,
        mode       VARCHAR(10) NOT NULL,
        line_ref   VARCHAR(40) NOT NULL DEFAULT '',
        line_name  VARCHAR(60) NOT NULL DEFAULT '',
        direction  TINYINT,
        from_id    VARCHAR(40) NOT NULL,
        from_name  VARCHAR(100) NOT NULL,
        to_id      VARCHAR(40) NOT NULL,
        to_name    VARCHAR(100) NOT NULL,
        PRIMARY KEY (route_id, seq)
    )$tail");
    foreach (['CREATE INDEX IF NOT EXISTS custom_route_origin ON custom_route (origin_lat, origin_lng)',
        'CREATE INDEX IF NOT EXISTS custom_route_author ON custom_route (author)'] as $sql) {
        try {
            $pdo->exec($sql);
        } catch (PDOException $e) {  // 舊版 MariaDB 不認得 IF NOT EXISTS 的索引：索引只是加速，沒有也能用
        }
    }
    return $done = true;
}

// ---------- 組路線時用的選項（全部查資料庫，不呼叫 TDX） ----------

/** 公車路線兩個方向的站牌 */
function custom_bus_stops(string $routeId): array
{
    $route = db_query('SELECT route_id, city, name_zh, departure, destination FROM bus_route WHERE route_id = ?', [$routeId]);
    if (!$route) {
        throw new AppError('找不到這條公車路線', 404);
    }
    $rows = db_query('SELECT rs.direction, rs.sequence, s.stop_id, s.name_zh, s.lat, s.lng FROM bus_route_stop rs
        JOIN bus_stop s ON s.stop_id = rs.stop_id WHERE rs.route_id = ? ORDER BY rs.direction, rs.sequence', [$routeId]) ?? [];
    $dirs = [];
    foreach ($rows as $r) {
        $dirs[(int) $r['direction']][] = ['id' => $r['stop_id'], 'name' => $r['name_zh'], 'lat' => (float) $r['lat'], 'lon' => (float) $r['lng']];
    }
    $out = [];
    foreach ($dirs as $d => $stops) {
        $out[] = ['direction' => $d, 'headsign' => end($stops)['name'], 'stops' => $stops];
    }
    return ['route_id' => $route[0]['route_id'], 'city' => $route[0]['city'], 'name' => $route[0]['name_zh'], 'directions' => $out];
}

/** 捷運、輕軌某條線依序的車站（上下車站前後順序決定方向） */
function custom_metro_stations(string $lineId): array
{
    $line = db_query('SELECT line_id, operator_id, code, name_zh, color FROM metro_line WHERE line_id = ?', [$lineId]);
    if (!$line) {
        throw new AppError('找不到這條捷運路線', 404);
    }
    $rows = db_query('SELECT ls.sequence, ls.run_time, s.station_id, s.name_zh, s.lat, s.lng FROM metro_line_station ls
        JOIN metro_station s ON s.station_id = ls.station_id WHERE ls.line_id = ? ORDER BY ls.sequence', [$lineId]) ?? [];
    return ['line_id' => $lineId, 'operator' => $line[0]['operator_id'], 'code' => $line[0]['code'], 'name' => $line[0]['name_zh'],
        'color' => $line[0]['color'], 'stations' => array_map(fn($r) => ['id' => $r['station_id'], 'name' => $r['name_zh'],
            'lat' => (float) $r['lat'], 'lon' => (float) $r['lng'], 'run' => $r['run_time'] === null ? null : (int) $r['run_time']], $rows)];
}

/** 全部捷運、輕軌路線（組路線的下拉選單） */
function custom_metro_lines(?float $lat = null, ?float $lon = null): array
{
    $rows = db_query('SELECT line_id, operator_id, code, name_zh, color FROM metro_line ORDER BY operator_id, code') ?? [];
    $lines = array_map(fn($r) => ['line_id' => $r['line_id'], 'operator' => $r['operator_id'], 'operator_name' => METRO_OPERATORS[$r['operator_id']] ?? $r['operator_id'],
        'code' => $r['code'], 'name' => $r['name_zh'], 'color' => $r['color']], $rows);
    if ($lat !== null && $lon !== null && function_exists('nearest_city')) {  // 附近城市的捷運排前面
        $ops = metro_operators_for(nearest_city($lat, $lon));
        usort($lines, fn($a, $b) => [in_array($a['operator'], $ops, true) ? 0 : 1] <=> [in_array($b['operator'], $ops, true) ? 0 : 1]);
    }
    return $lines;
}

/** 某個點附近的 YouBike 站（近的排前面） */
function custom_bikes_near(float $lat, float $lon, int $limit = 12, float $radius = 900): array
{
    $dLat = $radius / M_PER_DEG_LAT;
    $dLon = $radius / M_PER_DEG_LON;
    $rows = db_query('SELECT station_id, name_zh, lat, lng FROM bike_station WHERE lat BETWEEN ? AND ? AND lng BETWEEN ? AND ? LIMIT 400',
        [$lat - $dLat, $lat + $dLat, $lon - $dLon, $lon + $dLon]) ?? [];
    $out = [];
    foreach ($rows as $r) {
        $m = distance_m($lat, $lon, (float) $r['lat'], (float) $r['lng']);
        if ($m <= $radius) {
            $out[] = ['id' => $r['station_id'], 'name' => $r['name_zh'], 'lat' => (float) $r['lat'], 'lon' => (float) $r['lng'], 'm' => (int) round($m)];
        }
    }
    usort($out, fn($a, $b) => $a['m'] <=> $b['m']);
    return array_slice($out, 0, $limit);
}

/**
 * r12.1：臺鐵、高鐵車站（自己組路線用）：給 q 用站名找，給 lat/lon 列附近的（近的在前）
 * $system：tra、thsr
 */
function custom_rail_stations(string $system, ?string $q, ?float $lat, ?float $lon, int $limit = 12): array
{
    $table = $system === 'thsr' ? 'thsr_station' : 'tra_station';
    $nq = $q !== null ? normalize($q) : '';
    $rows = $nq !== '' ? (db_query("SELECT station_id, name_zh, lat, lng FROM $table WHERE search LIKE ? LIMIT 40", ["%$nq%"]) ?? [])
        : (db_query("SELECT station_id, name_zh, lat, lng FROM $table", []) ?? []);
    $out = array_map(fn($r) => ['id' => (string) $r['station_id'], 'name' => $r['name_zh'], 'lat' => (float) $r['lat'], 'lon' => (float) $r['lng']], $rows);
    if ($lat !== null && $lon !== null) {
        foreach ($out as &$x) {
            $x['m'] = (int) round(distance_m($lat, $lon, $x['lat'], $x['lon']));
        }
        unset($x);
        usort($out, fn($a, $b) => $a['m'] <=> $b['m']);
    }
    return array_slice($out, 0, $limit);
}

/**
 * r12.1：從站牌找公車（客運路線號碼難查時）：附近或同名的站牌 → 經過的路線、方向
 * 回傳 [{name, lat, lon, m?, routes: [{route_id, route, city, city_name, direction, headsign}]}]
 */
function custom_stop_routes(?string $q, ?float $lat, ?float $lon, int $limit = 8): array
{
    $nq = $q !== null ? normalize($q) : '';
    if ($nq !== '') {
        $stops = db_query('SELECT stop_id, name_zh, lat, lng FROM bus_stop WHERE search LIKE ? LIMIT 120', ["%$nq%"]) ?? [];
    } elseif ($lat !== null && $lon !== null) {
        $r = 400;
        $stops = db_query('SELECT stop_id, name_zh, lat, lng FROM bus_stop WHERE lat BETWEEN ? AND ? AND lng BETWEEN ? AND ? LIMIT 300',
            [$lat - $r / M_PER_DEG_LAT, $lat + $r / M_PER_DEG_LAT, $lon - $r / M_PER_DEG_LON, $lon + $r / M_PER_DEG_LON]) ?? [];
    } else {
        return [];
    }
    // 同名、300 公尺內的站牌合成一站（馬路兩邊）
    $groups = [];
    foreach ($stops as $st) {
        $key = null;
        foreach ($groups as $k => $g) {
            if ($g['name'] === $st['name_zh'] && distance_m($g['lat'], $g['lon'], (float) $st['lat'], (float) $st['lng']) < 300) {
                $key = $k;
                break;
            }
        }
        if ($key === null) {
            $groups[] = ['name' => $st['name_zh'], 'lat' => (float) $st['lat'], 'lon' => (float) $st['lng'], 'ids' => []];
            $key = count($groups) - 1;
        }
        $groups[$key]['ids'][] = $st['stop_id'];
    }
    foreach ($groups as &$g) {
        if ($lat !== null && $lon !== null) {
            $g['m'] = (int) round(distance_m($lat, $lon, $g['lat'], $g['lon']));
        }
    }
    unset($g);
    usort($groups, fn($a, $b) => ($a['m'] ?? 0) <=> ($b['m'] ?? 0));
    $groups = array_slice($groups, 0, $limit);
    foreach ($groups as &$g) {
        $in = implode(',', array_fill(0, count($g['ids']), '?'));
        $rows = db_query("SELECT DISTINCT rs.route_id, rs.direction, r.name_zh, r.city, r.departure, r.destination FROM bus_route_stop rs
            JOIN bus_route r ON r.route_id = rs.route_id WHERE rs.stop_id IN ($in) LIMIT 80", $g['ids']) ?? [];
        $g['routes'] = array_map(fn($r) => ['route_id' => $r['route_id'], 'route' => $r['name_zh'], 'city' => $r['city'],
            'city_name' => $r['city'] === INTERCITY ? '公路客運' : (CITY_NAMES[$r['city']] ?? $r['city']), 'direction' => (int) $r['direction'],
            'headsign' => (int) $r['direction'] === 1 ? $r['departure'] : $r['destination']], $rows);
        require_once __DIR__ . '/places.php';  // line_sort_key：數字的路線照號碼排
        usort($g['routes'], fn($a, $b) => line_sort_key($a['route']) <=> line_sort_key($b['route']));
        unset($g['ids']);
    }
    unset($g);
    return array_values(array_filter($groups, fn($g) => $g['routes']));
}

/** 用名字找 YouBike 站（例如「公館」） */
function custom_bikes_search(string $q, int $limit = 12): array
{
    $q = normalize($q);
    if ($q === '') {
        return [];
    }
    $rows = db_query('SELECT station_id, name_zh, lat, lng FROM bike_station WHERE search LIKE ? LIMIT ' . max(1, min(50, $limit)), ["%$q%"]) ?? [];
    return array_map(fn($r) => ['id' => $r['station_id'], 'name' => $r['name_zh'], 'lat' => (float) $r['lat'], 'lon' => (float) $r['lng']], $rows);
}

// ---------- 檢查、整理使用者組的路線 ----------

function custom_point(array $p, string $label): array
{
    if (!isset($p['lat'], $p['lon']) || !is_numeric($p['lat']) || !is_numeric($p['lon'])) {
        throw new AppError("缺少{$label}的座標", 400);
    }
    $lat = (float) $p['lat'];
    $lon = (float) $p['lon'];
    if ($lat < 20.5 || $lat > 27 || $lon < 117.5 || $lon > 123.5) {
        throw new AppError("{$label}不在臺灣範圍內", 400);
    }
    $name = trim(mb_substr(strip_tags((string) ($p['name'] ?? '')), 0, 60));
    return ['name' => $name !== '' ? $name : $label, 'lat' => round($lat, 6), 'lon' => round($lon, 6)];
}

/**
 * 每一段只收 ID，名稱、座標、沿途站都從資料庫補上：
 *   {mode: 'bus', route_id, direction, from_id, to_id}
 *   {mode: 'metro', line_id, from_id, to_id}
 *   {mode: 'bike', from_id, to_id}
 *   {mode: 'tra' 或 'thsr', from_id, to_id}（車站代碼；搭哪一班照時刻表自動選最早能搭的）
 */
function custom_resolve_legs(array $legs): array
{
    if (!$legs || count($legs) > CUSTOM_MAX_LEGS) {
        throw new AppError('路線要有 1 到 ' . CUSTOM_MAX_LEGS . ' 段', 400);
    }
    $out = [];
    foreach (array_values($legs) as $i => $l) {
        $n = $i + 1;
        $mode = (string) ($l['mode'] ?? '');
        $from = (string) ($l['from_id'] ?? '');
        $to = (string) ($l['to_id'] ?? '');
        if ($from === '' || $to === '' || $from === $to) {
            throw new AppError("第 {$n} 段要選不一樣的上車和下車地點", 400);
        }
        if ($mode === 'bus') {
            $info = custom_bus_stops((string) ($l['route_id'] ?? ''));
            $dir = null;
            foreach ($info['directions'] as $d) {
                if ((int) ($l['direction'] ?? -1) === $d['direction']) {
                    $dir = $d;
                }
            }
            if (!$dir) {
                throw new AppError("第 {$n} 段：這條公車沒有這個方向", 400);
            }
            $ids = array_column($dir['stops'], 'id');
            $a = array_search($from, $ids, true);
            $b = array_search($to, $ids, true);
            if ($a === false || $b === false || $a >= $b) {
                throw new AppError("第 {$n} 段：{$info['name']} 這個方向要先經過上車站再到下車站", 400);
            }
            $stops = array_slice($dir['stops'], $a, $b - $a + 1);
            $out[] = ['mode' => 'bus', 'line_ref' => $info['route_id'], 'line_name' => $info['name'], 'city' => $info['city'], 'direction' => $dir['direction'],
                'headsign' => $dir['headsign'], 'color' => null, 'stops' => $stops, 'run' => null];
        } elseif ($mode === 'metro') {
            $info = custom_metro_stations((string) ($l['line_id'] ?? ''));
            $ids = array_column($info['stations'], 'id');
            $a = array_search($from, $ids, true);
            $b = array_search($to, $ids, true);
            if ($a === false || $b === false) {
                throw new AppError("第 {$n} 段：車站不在 {$info['name']} 上", 400);
            }
            $forward = $a < $b;
            $seg = $forward ? array_slice($info['stations'], $a, $b - $a + 1) : array_reverse(array_slice($info['stations'], $b, $a - $b + 1));
            // 行駛時間：run 是「開到下一站」的秒數（順向）；反向用前一站的 run
            $run = 0;
            for ($k = min($a, $b); $k < max($a, $b); $k++) {
                $run += $info['stations'][$k]['run'] ?? 120;
            }
            $run += CUSTOM_METRO_DWELL * max(0, count($seg) - 2);
            $headsign = $forward ? end($info['stations'])['name'] : $info['stations'][0]['name'];
            $out[] = ['mode' => in_array($info['operator'], ['NTDLRT', 'NTALRT', 'KLRT'], true) ? 'lightrail' : 'metro', 'line_ref' => $info['line_id'],
                'line_name' => $info['name'], 'operator' => $info['operator'], 'code' => $info['code'], 'direction' => $forward ? 0 : 1,
                'headsign' => $headsign, 'color' => $info['color'], 'stops' => $seg, 'run' => $run];
        } elseif ($mode === 'bike') {
            $rows = db_query('SELECT station_id, name_zh, lat, lng FROM bike_station WHERE station_id IN (?, ?)', [$from, $to]) ?? [];
            $by = array_column($rows, null, 'station_id');
            if (!isset($by[$from], $by[$to])) {
                throw new AppError("第 {$n} 段：找不到這個 YouBike 站", 400);
            }
            $p = fn($r) => ['id' => $r['station_id'], 'name' => $r['name_zh'], 'lat' => (float) $r['lat'], 'lon' => (float) $r['lng']];
            $a = $p($by[$from]);
            $b = $p($by[$to]);
            if (distance_m($a['lat'], $a['lon'], $b['lat'], $b['lon']) > 15000) {
                throw new AppError("第 {$n} 段：YouBike 這段超過 15 公里，太遠了", 400);
            }
            $out[] = ['mode' => 'bike', 'line_ref' => '', 'line_name' => 'YouBike', 'direction' => null, 'headsign' => '', 'color' => null, 'stops' => [$a, $b], 'run' => null];
        } elseif ($mode === 'tra' || $mode === 'thsr') {
            $table = $mode === 'thsr' ? 'thsr_station' : 'tra_station';
            $rows = db_query("SELECT station_id, name_zh, lat, lng FROM $table WHERE station_id IN (?, ?)", [$from, $to]) ?? [];
            $by = array_column($rows, null, 'station_id');
            if (!isset($by[$from], $by[$to])) {
                throw new AppError("第 {$n} 段：找不到這個" . ($mode === 'thsr' ? '高鐵' : '臺鐵') . '車站', 400);
            }
            $p = fn($r) => ['id' => (string) $r['station_id'], 'name' => $r['name_zh'], 'lat' => (float) $r['lat'], 'lon' => (float) $r['lng']];
            $out[] = ['mode' => $mode, 'line_ref' => $mode, 'line_name' => $mode === 'thsr' ? '高鐵' : '臺鐵', 'direction' => null, 'headsign' => $p($by[$to])['name'],
                'color' => null, 'stops' => [$p($by[$from]), $p($by[$to])], 'run' => null];
        } else {
            throw new AppError("第 {$n} 段：交通方式要是 YouBike、公車、捷運、臺鐵或高鐵", 400);
        }
    }
    return $out;
}

/** 搭法的代號：同一個起訖附近、同樣的搭法只存一筆（再有人存就加次數） */
function custom_signature(array $legs): string
{
    return mb_substr(implode('|', array_map(fn($l) => "{$l['mode']}:{$l['line_ref']}@{$l['stops'][0]['id']}>" . end($l['stops'])['id'], $legs)), 0, 250);
}

/** 給清單、後台看的摘要（跟「大家常這樣走」同樣的格式） */
function custom_summary(array $legs): array
{
    return array_map(fn($l) => ['mode' => $l['mode'], 'line' => $l['line_name'], 'from' => $l['stops'][0]['name'], 'to' => end($l['stops'])['name'],
        'color' => $l['color'] && preg_match('/^#[0-9A-Fa-f]{6}$/', $l['color']) ? $l['color'] : null], $legs);
}

// ---------- 估算時間：組成跟 TDX 規劃一樣格式的方案，前端的卡片、詳細、地圖、導航都能直接用 ----------

function custom_iso(int $ts): string
{
    return iso_time((new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('Asia/Taipei')));
}

/**
 * 臺鐵、高鐵：從 A 站在 $after（時間戳）之後最早開、而且會停 B 站的那班車
 * 回傳 ['no', 'type'（短）, 'type_full', 'via', 'route', 'to', 'dep', 'arr'（時間戳）]；今天的時刻表沒有就 null
 */
function custom_rail_train(string $system, array $a, array $b, int $after): ?array
{
    try {
        require_once __DIR__ . '/rail.php';
        $trains = rail_model($system)['trains'];
    } catch (Throwable $e) {
        return null;
    }
    $norm = fn($n) => preg_replace('/(火車站|車站|站)$/u', '', str_replace('臺', '台', trim((string) $n)));
    $day = (new DateTimeImmutable('@' . $after))->setTimezone(new DateTimeZone('Asia/Taipei'))->setTime(0, 0);
    $best = null;
    foreach ($trains as $t) {
        $i = null;
        foreach ($t['stops'] as $k => $st) {
            if ($i === null && ((string) $st['id'] === (string) $a['id'] || $norm($st['name']) === $norm($a['name']))) {
                $i = $k;
            } elseif ($i !== null && ((string) $st['id'] === (string) $b['id'] || $norm($st['name']) === $norm($b['name']))) {
                $dep = $day->getTimestamp() + (int) round($t['stops'][$i]['dep'] * 60);
                $arr = $day->getTimestamp() + (int) round($st['arr'] * 60);
                if ($dep >= $after && (!$best || $dep < $best['dep'] || ($dep === $best['dep'] && $arr < $best['arr']))) {
                    $best = ['no' => $t['no'], 'type' => rail_short_type((string) $t['type'], $system), 'type_full' => (string) $t['type'],
                        'via' => $t['via'] ?? null, 'route' => $t['from'] . '－' . $t['to'], 'to' => $t['to'], 'dep' => $dep, 'arr' => $arr];
                }
                break;
            }
        }
    }
    return $best;
}

/** 捷運大約幾分鐘一班（尖峰 4、離峰 7、深夜 10），等車抓一半 */
function custom_metro_wait(int $ts): int
{
    $t = (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('Asia/Taipei'));
    $h = (int) $t->format('G');
    $weekday = (int) $t->format('N') <= 5;
    $headway = $h >= 23 || $h < 6 ? 10 : ($weekday && (($h >= 7 && $h < 9) || ($h >= 17 && $h < 19.5)) ? 4 : 7);
    return (int) round($headway * 60 / 2);
}

/** 公車：有首末班資料的話用班距的一半，沒有就抓 5 分 */
function custom_bus_wait(string $routeId, int $direction): int
{
    $r = db_query('SELECT headway FROM bus_service_hours WHERE route_id = ? AND direction = ? AND headway IS NOT NULL LIMIT 1', [$routeId, $direction], true);
    $h = $r ? (float) $r[0]['headway'] : 0;
    return $h > 0 ? (int) round(min(20, max(3, $h)) * 60 / 2) : 300;
}

/** 同一個轉乘站區的兩個捷運站（例如中正紀念堂綠線、紅線）：官方轉乘時間；不同站區回傳 null */
function custom_transfer_time(string $a, string $b): ?int
{
    $rows = db_query('SELECT station_id, hub_id, name_zh FROM metro_station WHERE station_id IN (?, ?)', [$a, $b], true) ?? [];
    if (count($rows) !== 2) {
        return null;
    }
    $same = ($rows[0]['hub_id'] && $rows[0]['hub_id'] === $rows[1]['hub_id']) || $rows[0]['name_zh'] === $rows[1]['name_zh'];
    if (!$same) {
        return null;
    }
    $pid = fn($id) => 'metro:' . str_replace('-', ':', $id);  // 轉乘路徑用車站的 place id（metro:TRTC:G10）
    $p = db_query('SELECT walk_time FROM transfer_path WHERE from_id = ? AND to_id = ? LIMIT 1', [$pid($a), $pid($b)], true);
    return $p ? max(60, (int) $p[0]['walk_time']) : 240;
}

function custom_walk_leg(array $a, array $b, int &$t, int $extra = 0): ?array
{
    $m = distance_m($a['lat'], $a['lon'], $b['lat'], $b['lon']);
    if ($m < 40 && !$extra) {
        return null;
    }
    $dist = (int) round($m * 1.3);
    $dur = (int) round($dist / CUSTOM_WALK_MPS) + $extra;
    $leg = ['mode' => 'walk', 'line' => '', 'name' => '', 'headsign' => '', 'operator' => '', 'color' => null,
        'from' => ['name' => $a['name'], 'lat' => $a['lat'], 'lon' => $a['lon'], 'time' => custom_iso($t)],
        'to' => ['name' => $b['name'], 'lat' => $b['lat'], 'lon' => $b['lon'], 'time' => custom_iso($t + $dur)],
        'duration' => $dur, 'distance' => $dist, 'stops' => null, 'fare' => null,
        'geometry' => [[$a['lon'], $a['lat']], [$b['lon'], $b['lat']]]];
    $t += $dur;
    return $leg;
}

/**
 * 一條自訂路線 → 方案（journey）。$o、$d 是這次查詢的起訖點（頭尾自動補走路）；$start 是出發時間（秒）。
 * $arriveBy：給的是抵達時間，往回推出發時間。
 */
function custom_journey(array $route, array $o, array $d, int $start, bool $arriveBy = false): array
{
    if ($arriveBy) {  // 先照「現在出發」算總時間，再往回推
        $probe = custom_journey($route, $o, $d, $start, false);
        $start -= (int) $probe['duration'];
    }
    $legs = $route['legs'];
    $t = $start;
    $out = [];
    $prevEnd = ['name' => $o['name'], 'lat' => $o['lat'], 'lon' => $o['lon']];
    $prevLeg = null;
    foreach ($legs as $i => $l) {
        $first = $l['stops'][0];
        $last = end($l['stops']);
        // 換車：同一個捷運轉乘站區用官方轉乘時間，其他走路（進捷運站多 1.5 分）
        $tt = $prevLeg && in_array($prevLeg['mode'], ['metro', 'lightrail'], true) && in_array($l['mode'], ['metro', 'lightrail'], true)
            ? custom_transfer_time(end($prevLeg['stops'])['id'], $first['id']) : null;
        if ($tt !== null) {
            $out[] = ['mode' => 'station', 'line' => '', 'name' => '轉乘', 'headsign' => '', 'operator' => '', 'color' => null,
                'from' => ['name' => $prevEnd['name'], 'lat' => $prevEnd['lat'], 'lon' => $prevEnd['lon'], 'time' => custom_iso($t)],
                'to' => ['name' => $first['name'], 'lat' => $first['lat'], 'lon' => $first['lon'], 'time' => custom_iso($t + $tt)],
                'duration' => $tt, 'distance' => null, 'stops' => null, 'fare' => null, 'geometry' => [[$prevEnd['lon'], $prevEnd['lat']], [$first['lon'], $first['lat']]]];
            $t += $tt;
        } else {
            $extra = in_array($l['mode'], ['metro', 'lightrail'], true) ? 90 : 0;
            $w = custom_walk_leg($prevEnd, $first, $t, $extra);
            if ($w) {
                $out[] = $w;
            }
        }
        // 等車、搭乘
        if ($l['mode'] === 'bike') {
            $dist = (int) round(distance_m($first['lat'], $first['lon'], $last['lat'], $last['lon']) * 1.3);
            $dur = 120 + (int) round($dist / CUSTOM_BIKE_MPS);  // 借車、還車各約 1 分
            $wait = 0;
        } elseif ($l['mode'] === 'bus') {
            $wait = custom_bus_wait($l['line_ref'], (int) $l['direction']);
            $dur = max(120, (count($l['stops']) - 1) * CUSTOM_BUS_STOP_SEC);
            $dist = null;
        } elseif ($l['mode'] === 'tra' || $l['mode'] === 'thsr') {
            // 照今天的時刻表找最早能搭的那班（進站、買票留 3 分）；找不到就用距離粗估
            $train = custom_rail_train($l['mode'], $first, $last, $t + 180);
            if ($train) {
                $wait = $train['dep'] - $t;
                $dur = max(60, $train['arr'] - $train['dep']);
                $l['train'] = $train;
            } else {
                $wait = 600;
                $dur = (int) round(distance_m($first['lat'], $first['lon'], $last['lat'], $last['lon']) * 1.2 / ($l['mode'] === 'thsr' ? 55 : 16));
            }
            $dist = null;
        } else {
            $wait = custom_metro_wait($t);
            $dur = max(90, (int) $l['run']);
            $dist = null;
        }
        if ($wait > 0) {
            $out[] = ['mode' => 'wait', 'line' => '', 'name' => '', 'headsign' => '', 'operator' => '', 'color' => null,
                'from' => ['name' => $first['name'], 'lat' => $first['lat'], 'lon' => $first['lon'], 'time' => custom_iso($t)],
                'to' => ['name' => $first['name'], 'lat' => $first['lat'], 'lon' => $first['lon'], 'time' => custom_iso($t + $wait)],
                'duration' => $wait, 'distance' => null, 'stops' => null, 'fare' => null, 'geometry' => [], 'estimated' => true];
            $t += $wait;
        }
        $mid = array_slice($l['stops'], 1, -1);
        $per = count($l['stops']) > 1 ? $dur / (count($l['stops']) - 1) : $dur;
        $via = [];
        foreach ($mid as $k => $s) {
            $via[] = ['name' => $s['name'], 'time' => custom_iso((int) round($t + $per * ($k + 1))), 'lat' => $s['lat'], 'lon' => $s['lon']];
        }
        $leg = ['mode' => $l['mode'], 'line' => $l['line_name'], 'name' => $l['line_name'], 'headsign' => $l['headsign'],
            'operator' => $l['mode'] === 'bike' ? 'YouBike' : ($l['operator'] ?? ''), 'color' => $l['color'],
            'from' => ['name' => $first['name'], 'lat' => $first['lat'], 'lon' => $first['lon'], 'time' => custom_iso($t), 'id' => $first['id']],
            'to' => ['name' => $last['name'], 'lat' => $last['lat'], 'lon' => $last['lon'], 'time' => custom_iso($t + $dur), 'id' => $last['id']],
            'duration' => $dur, 'distance' => $dist, 'stops' => $l['mode'] === 'bike' ? null : count($l['stops']) - 1, 'fare' => $l['mode'] === 'bus' ? 15 : null,
            'geometry' => array_map(fn($s) => [$s['lon'], $s['lat']], $l['stops']), 'estimated' => true];
        if ($l['mode'] !== 'bike') {
            $leg['via'] = $via;
        }
        if (($l['mode'] === 'tra' || $l['mode'] === 'thsr') && !empty($l['train'])) {
            $tr = $l['train'];
            $leg += ['train_no' => $tr['no'], 'train_type' => $tr['type'], 'train_type_full' => $tr['type_full'], 'train_route' => $tr['route']];
            if ($tr['via']) {
                $leg['train_via'] = $tr['via'];
            }
            $leg['headsign'] = $tr['to'];
            $leg['estimated'] = false;  // 照時刻表的時間
            require_once __DIR__ . '/fares.php';
            try {
                $leg['fare'] = rail_fare($l['mode'], $leg['from'], $leg['to'], $tr['type_full']);
                $leg['fare_note'] = $leg['fare'] !== null ? ($l['mode'] === 'thsr' ? '標準車廂對號座' : '全票') : null;
            } catch (Throwable $e) {
            }
        }
        if ($l['mode'] === 'bus') {
            $leg['route_id'] = $l['line_ref'];
            $leg['city'] = $l['city'] ?? null;
            $leg['direction'] = (int) $l['direction'];
        }
        if (in_array($l['mode'], ['metro', 'lightrail'], true)) {
            $leg['metro'] = ['operator' => $l['operator'], 'line' => $l['code']];
        }
        $out[] = $leg;
        $t += $dur;
        $prevEnd = $last;
        $prevLeg = $l;
    }
    $w = custom_walk_leg($prevEnd, ['name' => $d['name'], 'lat' => $d['lat'], 'lon' => $d['lon']], $t);
    if ($w) {
        $out[] = $w;
    }
    $rides = array_values(array_filter($out, fn($l) => !in_array($l['mode'], ['walk', 'wait', 'station'], true)));
    $transit = array_values(array_filter($rides, fn($l) => $l['mode'] !== 'bike'));
    $fares = array_map(fn($l) => $l['fare'], $transit);
    $known = array_filter($fares, fn($f) => $f !== null);
    return ['id' => 'c' . $route['id'] . '-' . intdiv($start, 60), 'rank' => 0, 'depart' => custom_iso($start), 'arrive' => custom_iso($t),
        'duration' => $t - $start, 'transfers' => max(0, count($rides) - 1),  // 自己組的：騎 YouBike 換捷運也算一次轉乘
        'walk_m' => array_sum(array_map(fn($l) => $l['mode'] === 'walk' ? ($l['distance'] ?? 0) : 0, $out)),
        'fare' => $known ? (int) array_sum($known) : null, 'fare_partial' => $known && count($known) < count($fares),
        'modes' => array_column($rides, 'mode'), 'legs' => $out, 'source' => 'custom',
        'custom' => ['id' => $route['id'], 'saved' => (int) ($route['saved'] ?? 1), 'used' => (int) ($route['used'] ?? 0)]];
}

// ---------- 資料庫 ----------

function custom_author(string $session): string
{
    return substr(hash('sha256', 'custom-route|' . $session), 0, 16);
}

/** 存一條路線。同樣起訖附近、同樣搭法已經有人存過：不重複存，次數加一 */
function custom_save(array $o, array $d, array $legs, string $session): array
{
    if (!custom_routes_ensure()) {
        throw new AppError('資料庫還沒準備好，暫時不能儲存', 503);
    }
    if (strlen($session) < 8) {
        throw new AppError('缺少瀏覽器代號（session）', 400);
    }
    $author = custom_author($session);
    $now = now_taipei();
    $since = $now->modify('-1 day')->format('Y-m-d H:i:s');
    $n = db_query('SELECT COUNT(*) AS n FROM custom_route WHERE author = ? AND created_at > ?', [$author, $since]);
    if ($n && (int) $n[0]['n'] >= CUSTOM_SAVES_PER_DAY) {
        throw new AppError('今天存太多條了，明天再存', 429);
    }
    $sig = custom_signature($legs);
    $same = db_query('SELECT route_id FROM custom_route WHERE signature = ? AND origin_lat BETWEEN ? AND ? AND origin_lng BETWEEN ? AND ?
        AND dest_lat BETWEEN ? AND ? AND dest_lng BETWEEN ? AND ? LIMIT 1', [$sig,
        $o['lat'] - CUSTOM_NEAR_DEG / 2, $o['lat'] + CUSTOM_NEAR_DEG / 2, $o['lon'] - CUSTOM_NEAR_DEG / 2, $o['lon'] + CUSTOM_NEAR_DEG / 2,
        $d['lat'] - CUSTOM_NEAR_DEG / 2, $d['lat'] + CUSTOM_NEAR_DEG / 2, $d['lon'] - CUSTOM_NEAR_DEG / 2, $d['lon'] + CUSTOM_NEAR_DEG / 2]);
    $est = custom_journey(['id' => 'x', 'legs' => $legs], $o, $d, $now->getTimestamp());
    $min = (int) round($est['duration'] / 60);
    $pdo = db();
    if ($same) {
        $id = $same[0]['route_id'];
        $pdo->prepare('UPDATE custom_route SET times_saved = times_saved + 1 WHERE route_id = ?')->execute([$id]);
        return ['id' => $id, 'existing' => true, 'minutes' => $min];
    }
    $id = bin2hex(random_bytes(5));
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO custom_route (route_id, origin_name, origin_lat, origin_lng, dest_name, dest_lat, dest_lng, signature, summary,
            est_minutes, times_saved, times_used, hidden, author, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 0, 0, ?, ?)')
            ->execute([$id, $o['name'], $o['lat'], $o['lon'], $d['name'], $d['lat'], $d['lon'], $sig,
                json_encode(custom_summary($legs), JSON_UNESCAPED_UNICODE), $min, $author, $now->format('Y-m-d H:i:s')]);
        $ins = $pdo->prepare('INSERT INTO custom_route_leg (route_id, seq, mode, line_ref, line_name, direction, from_id, from_name, to_id, to_name)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($legs as $k => $l) {
            $ins->execute([$id, $k + 1, $l['mode'] === 'lightrail' ? 'metro' : $l['mode'], $l['line_ref'], $l['line_name'], $l['direction'],
                $l['stops'][0]['id'], $l['stops'][0]['name'], end($l['stops'])['id'], end($l['stops'])['name']]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return ['id' => $id, 'existing' => false, 'minutes' => $min];
}

/** 從資料庫讀回一條路線（每段重新對資料庫解析，站點改名、路線調整也跟著更新） */
function custom_load(string $id, bool $includeHidden = false): ?array
{
    if (!custom_routes_ensure() || !preg_match('/^[0-9a-f]{10}$/', $id)) {
        return null;
    }
    $r = db_query('SELECT * FROM custom_route WHERE route_id = ?' . ($includeHidden ? '' : ' AND hidden = 0'), [$id]);
    if (!$r) {
        return null;
    }
    $rows = db_query('SELECT * FROM custom_route_leg WHERE route_id = ? ORDER BY seq', [$id]) ?? [];
    $in = array_map(fn($l) => ['mode' => $l['mode'], 'route_id' => $l['line_ref'], 'line_id' => $l['line_ref'], 'direction' => $l['direction'],
        'from_id' => $l['from_id'], 'to_id' => $l['to_id']], $rows);
    try {
        $legs = custom_resolve_legs($in);
    } catch (AppError $e) {  // 路線或站牌被撤掉了：先不顯示
        return null;
    }
    $row = $r[0];
    return ['id' => $row['route_id'], 'legs' => $legs, 'saved' => (int) $row['times_saved'], 'used' => (int) $row['times_used'],
        'origin' => ['name' => $row['origin_name'], 'lat' => (float) $row['origin_lat'], 'lon' => (float) $row['origin_lng']],
        'dest' => ['name' => $row['dest_name'], 'lat' => (float) $row['dest_lat'], 'lon' => (float) $row['dest_lng']],
        'minutes' => (int) $row['est_minutes'], 'hidden' => (bool) $row['hidden'], 'author' => $row['author']];
}

/** 起點、終點都在附近（約 700 公尺內）的自訂路線，存的次數、用的次數多的排前面 */
function custom_find(array $o, array $d, int $limit = 3): array
{
    if (!custom_routes_ensure()) {
        return [];
    }
    $k = CUSTOM_NEAR_DEG;
    $rows = db_query('SELECT route_id FROM custom_route WHERE hidden = 0 AND origin_lat BETWEEN ? AND ? AND origin_lng BETWEEN ? AND ?
        AND dest_lat BETWEEN ? AND ? AND dest_lng BETWEEN ? AND ? ORDER BY times_saved + times_used DESC, created_at DESC LIMIT ' . max(1, min(10, $limit * 2)),
        [$o['lat'] - $k, $o['lat'] + $k, $o['lon'] - $k, $o['lon'] + $k, $d['lat'] - $k, $d['lat'] + $k, $d['lon'] - $k, $d['lon'] + $k], true) ?? [];
    $out = [];
    foreach ($rows as $r) {
        if (($route = custom_load($r['route_id'])) && count($out) < $limit) {
            $out[] = $route;
        }
    }
    return $out;
}

/** 有人照這條走（按了「就搭這個」或開始導航） */
function custom_mark_used(string $id): bool
{
    if (!custom_routes_ensure() || !preg_match('/^[0-9a-f]{10}$/', $id)) {
        return false;
    }
    $st = db()->prepare('UPDATE custom_route SET times_used = times_used + 1, last_used = ? WHERE route_id = ?');
    $st->execute([now_taipei()->format('Y-m-d H:i:s'), $id]);
    return $st->rowCount() > 0;
}

/** 本人刪除（同一個瀏覽器）；後台用 custom_admin */
function custom_delete_own(string $id, string $session): bool
{
    $r = custom_load($id, true);
    if (!$r || !hash_equals($r['author'], custom_author($session))) {
        throw new AppError('只能刪除自己存的路線', 403);
    }
    return custom_delete($id);
}

function custom_delete(string $id): bool
{
    $pdo = db();
    $pdo->prepare('DELETE FROM custom_route_leg WHERE route_id = ?')->execute([$id]);
    $st = $pdo->prepare('DELETE FROM custom_route WHERE route_id = ?');
    $st->execute([$id]);
    return $st->rowCount() > 0;
}

/** 後台：最近的自訂路線 */
function custom_admin_list(int $limit = 50): array
{
    if (!custom_routes_ensure()) {
        return [];
    }
    $rows = db_query('SELECT route_id, origin_name, dest_name, summary, est_minutes, times_saved, times_used, hidden, created_at, last_used
        FROM custom_route ORDER BY created_at DESC LIMIT ' . max(1, min(200, $limit)), [], true) ?? [];
    return array_map(fn($r) => ['id' => $r['route_id'], 'from' => $r['origin_name'], 'to' => $r['dest_name'],
        'rides' => json_decode($r['summary'], true) ?: [], 'minutes' => (int) $r['est_minutes'], 'saved' => (int) $r['times_saved'],
        'used' => (int) $r['times_used'], 'hidden' => (bool) $r['hidden'], 'created' => $r['created_at'], 'last_used' => $r['last_used']], $rows);
}

function custom_set_hidden(string $id, bool $hidden): bool
{
    if (!custom_routes_ensure()) {
        return false;
    }
    $st = db()->prepare('UPDATE custom_route SET hidden = ? WHERE route_id = ?');
    $st->execute([$hidden ? 1 : 0, $id]);
    return $st->rowCount() > 0;
}
