<?php
// 建立（或更新）車站資料庫的流程。執行方式見 tools/seed.php。
//
// 免費方案的 TDX 每分鐘只能呼叫 5 次，第一次建完全部大約要 10～15 分鐘；網站在這期間照常可以用，
// 建資料庫的程式會留一次額度給網站。之後再啟動，7 天內做過的步驟會跳過（公車是 30 天）。

require_once __DIR__ . '/catalog.php';

function say(string $text): void
{
    echo '[' . date('H:i:s') . "] $text\n";
}

function seed_schema_path(): string
{
    // Docker 裡 sql 資料夾掛在 /app/sql；在自己電腦直接跑時在專題資料夾的 sql/
    foreach ([dirname(__DIR__) . '/sql/schema.sql', dirname(__DIR__, 2) . '/sql/schema.sql'] as $p) {
        if (is_file($p)) {
            return $p;
        }
    }
    throw new AppError('找不到 sql/schema.sql', 500);
}

// ---------- 各個步驟 ----------

function save_rows(string $table, array $cols, array $rows): int
{
    return db_save(db(), $table, $cols, $rows);
}

function step_tra(): string
{
    $rows = parse_tra_stations(tdx_cached('v3/Rail/TRA/Station', WEEK));
    save_rows('tra_station', ['station_id', 'name_zh', 'name_en', 'search', 'city', 'station_class', 'lat', 'lng'], $rows);
    return count($rows) . ' 站';
}

function step_thsr(): string
{
    $rows = parse_thsr_stations(tdx_cached('v2/Rail/THSR/Station', WEEK));
    save_rows('thsr_station', ['station_id', 'name_zh', 'name_en', 'search', 'lat', 'lng'], $rows);
    save_rows('operator', ['operator_id', 'name_zh', 'name_en'], [
        ['operator_id' => 'TRA', 'name_zh' => '臺鐵', 'name_en' => 'Taiwan Railway'],
        ['operator_id' => 'THSR', 'name_zh' => '台灣高鐵', 'name_en' => 'Taiwan High Speed Rail']]);
    return count($rows) . ' 站';
}

function step_metro(string $op): string
{
    $base = 'v2/Rail/Metro';
    $stations = parse_metro_stations($op, tdx_cached("$base/Station/$op", WEEK));
    $known = array_fill_keys(array_column($stations, 'station_id'), true);
    $sol = tdx_cached("$base/StationOfLine/$op", WEEK);
    $s2s = tdx_optional("$base/S2STravelTime/$op");
    $lines = parse_metro_lines($op, tdx_optional("$base/Line/$op"), $sol);
    $lineStations = parse_line_stations($op, $sol, $s2s, $known);
    $firstLast = parse_first_last($op, tdx_optional("$base/FirstLastTimetable/$op"), $known);
    // 官方轉乘時間（同一站換線要走幾分鐘），算轉乘站區時用
    $official = [];
    foreach (tdx_optional("$base/LineTransfer/$op") as $t) {
        $a = "$op-" . ($t['FromStationID'] ?? '');
        $b = "$op-" . ($t['ToStationID'] ?? '');
        if (isset($known[$a], $known[$b]) && $a !== $b && is_numeric($t['TransferTime'] ?? null) && $t['TransferTime'] > 0) {
            $official["$a>$b"] = (int) round($t['TransferTime'] * 60);
        }
    }
    cache_put("official_transfers:$op", $official);
    $pdo = db();
    $pdo->beginTransaction();
    save_rows('operator', ['operator_id', 'name_zh', 'name_en'], [['operator_id' => $op, 'name_zh' => METRO_OPERATORS[$op] ?? $op]]);
    save_rows('metro_station', ['station_id', 'operator_id', 'code', 'name_zh', 'name_en', 'search', 'light_rail', 'lat', 'lng'], $stations);
    save_rows('metro_line', ['line_id', 'operator_id', 'code', 'name_zh', 'name_en', 'color'], $lines);
    $pdo->prepare('DELETE FROM metro_line_station WHERE line_id LIKE ?')->execute(["$op-%"]);
    save_rows('metro_line_station', ['line_id', 'sequence', 'station_id', 'run_time'], $lineStations);
    $pdo->prepare('DELETE FROM metro_first_last WHERE station_id LIKE ?')->execute(["$op-%"]);
    save_rows('metro_first_last', ['station_id', 'line_id', 'destination', 'service_day', 'first_time', 'last_time'], $firstLast);
    $pdo->commit();
    return count($stations) . ' 站、' . count($lines) . ' 條線、首末班 ' . count($firstLast) . ' 筆';
}

function step_metro_exits(string $op): string
{
    $known = array_fill_keys(array_column(db_query('SELECT station_id FROM metro_station WHERE operator_id = ?', [$op]) ?? [], 'station_id'), true);
    $exits = parse_exits($op, tdx_optional("v2/Rail/Metro/StationExit/$op"), $known);
    db()->prepare('DELETE FROM metro_exit WHERE station_id LIKE ?')->execute(["$op-%"]);
    save_rows('metro_exit', ['station_id', 'exit_id', 'name_zh', 'description', 'elevator', 'escalator', 'stair', 'lat', 'lng'], $exits);
    return count($exits) . ' 個出口（' . count(array_filter($exits, fn($e) => $e['elevator'])) . ' 個有電梯）';
}

/** 捷運路線模型（地圖上的捷運列車位置要用）：先在這裡算好，網頁第一次打開就有 */
function step_metro_model(string $op): string
{
    require_once LIB_DIR . '/metro.php';
    $model = metro_build($op);
    cache_put(METRO_MODEL_KEY . $op, $model);
    return metro_model_summary($model);
}

function step_bike(string $city): string
{
    $rows = parse_bike_stations($city, tdx_cached("v2/Bike/Station/City/$city", WEEK));
    save_rows('bike_station', ['station_id', 'city', 'name_zh', 'name_en', 'search', 'capacity', 'lat', 'lng'], $rows);
    return count($rows) . ' 站';
}

function step_bus(string $city): string
{
    // 公車資料很大（一個縣市十幾 MB），流量也算額度，所以存檔 30 天才重抓
    $area = $city === INTERCITY ? 'InterCity' : "City/$city";
    $routesRaw = tdx_cached("v2/Bus/Route/$area", MONTH);
    $sor = tdx_cached("v2/Bus/StopOfRoute/$area", MONTH);
    $stopsRaw = tdx_optional("v2/Bus/Stop/$area", MONTH);
    [$operators, $routes] = parse_bus_routes($city, $routesRaw);
    $stops = parse_bus_stops($city, $stopsRaw, $sor);
    $links = parse_route_stops($sor, array_fill_keys(array_column($routes, 'route_id'), true),
        array_fill_keys(array_column($stops, 'stop_id'), true));
    $pdo = db();
    $pdo->beginTransaction();
    save_rows('operator', ['operator_id', 'name_zh', 'name_en'], $operators);
    save_rows('bus_route', ['route_id', 'city', 'name_zh', 'name_en', 'search', 'fare', 'departure', 'destination', 'operator_id'], $routes);
    save_rows('bus_stop', ['stop_id', 'city', 'name_zh', 'name_en', 'search', 'bearing', 'station_id', 'lat', 'lng'], $stops);
    $pdo->prepare('DELETE FROM bus_route_stop WHERE route_id LIKE ?')->execute([($city === INTERCITY ? 'THB' : (CITY_PREFIX[$city] ?? '???')) . '%']);
    save_rows('bus_route_stop', ['route_id', 'direction', 'sequence', 'stop_id'], $links);
    $pdo->commit();
    require_once __DIR__ . '/hints.php';
    bus_stop_address_build($city, $stopsRaw);  // 站牌地址（規劃結果顯示站牌在哪裡）
    return count($routes) . ' 條路線、' . count($stops) . ' 個站牌';
}

function step_bus_hours(string $city): string
{
    $prefix = $city === INTERCITY ? 'THB' : (CITY_PREFIX[$city] ?? '???');
    $routes = array_fill_keys(array_column(db_query('SELECT route_id FROM bus_route WHERE route_id LIKE ?', ["$prefix%"]) ?? [], 'route_id'), true);
    $hours = parse_bus_hours(tdx_optional($city === INTERCITY ? 'v2/Bus/Schedule/InterCity' : "v2/Bus/Schedule/City/$city", MONTH), $routes);
    db()->prepare('DELETE FROM bus_service_hours WHERE route_id LIKE ?')->execute(["$prefix%"]);
    save_rows('bus_service_hours', ['route_id', 'direction', 'service_day', 'first_time', 'last_time', 'headway'], $hours);
    return count(array_unique(array_column($hours, 'route_id'))) . ' 條路線有首末班';
}

/** 轉乘站區，然後整理出搜尋用的 place 表 */
function step_air_and_ports(): string
{
    require_once __DIR__ . '/air.php';
    require_once __DIR__ . '/ship.php';
    $air = parse_airports(tdx_optional('v2/Air/Airport', MONTH));
    $ports = parse_ports(tdx_optional('v3/Ship/Port', MONTH));
    save_rows('terminal', ['terminal_id', 'kind', 'name_zh', 'name_en', 'search', 'city', 'lat', 'lng'], array_merge($air, $ports));
    return count($air) . ' 個機場、' . count($ports) . ' 個港口';
}

function step_hubs_and_places(): string
{
    $pdo = db();
    $stations = [];
    foreach (db_query('SELECT station_id AS id, name_zh, name_en, lat, lng FROM tra_station') ?? [] as $r) {
        $stations[] = ['kind' => 'tra', 'table' => 'tra_station', 'name' => $r['name_zh']] + $r;
    }
    foreach (db_query('SELECT station_id AS id, name_zh, name_en, lat, lng FROM thsr_station') ?? [] as $r) {
        $stations[] = ['kind' => 'thsr', 'table' => 'thsr_station', 'name' => $r['name_zh']] + $r;
    }
    foreach (db_query('SELECT station_id AS id, name_zh, name_en, lat, lng, light_rail FROM metro_station') ?? [] as $r) {
        $stations[] = ['kind' => $r['light_rail'] ? 'lightrail' : 'metro', 'table' => 'metro_station', 'name' => $r['name_zh']] + $r;
    }
    foreach ($stations as &$s) {
        $s['lat'] = (float) $s['lat'];
        $s['lng'] = (float) $s['lng'];
    }
    unset($s);
    $hubs = cluster_hubs($stations);
    $byKey = [];
    foreach ($stations as $s) {
        $byKey["{$s['table']}|{$s['id']}"] = $s;
    }
    $official = [];
    foreach (DB_METRO_OPERATORS as $op) {
        $official += cache_peek("official_transfers:$op", 365 * DAY) ?? [];
    }
    $paths = transfer_paths($hubs, $byKey, $official);

    $pdo->beginTransaction();
    $pdo->exec('DELETE FROM transfer_hub');
    $pdo->exec('DELETE FROM transfer_path');
    save_rows('transfer_hub', ['hub_id', 'name_zh', 'name_en', 'search', 'member_count', 'lat', 'lng'], array_map(fn($h) => [
        'hub_id' => $h['hub_id'], 'name_zh' => $h['name_zh'], 'name_en' => $h['name_en'], 'search' => normalize($h['name_zh']),
        'member_count' => count($h['members']), 'lat' => $h['lat'], 'lng' => $h['lng']], $hubs));
    save_rows('transfer_path', ['hub_id', 'from_id', 'to_id', 'walk_time', 'source'], $paths);
    foreach (['tra_station', 'thsr_station', 'metro_station', 'bus_stop', 'bike_station'] as $table) {
        $pdo->exec("UPDATE $table SET hub_id = NULL, walk_time = NULL");
    }
    $update = [];
    foreach ($hubs as $h) {
        foreach ($h['members'] as [$table, $id, $walk]) {
            $update[$table] ??= $pdo->prepare("UPDATE $table SET hub_id = ?, walk_time = ? WHERE station_id = ?");
            $update[$table]->execute([$h['hub_id'], $walk, $id]);
        }
    }
    $multi = array_values(array_filter($hubs, fn($h) => count($h['members']) >= 2));
    foreach (['bus_stop' => 'stop_id', 'bike_station' => 'station_id'] as $table => $key) {
        $points = db_query("SELECT $key AS id, lat, lng FROM $table") ?? [];
        $st = $pdo->prepare("UPDATE $table SET hub_id = ?, walk_time = ? WHERE $key = ?");
        foreach (assign_to_hubs($points, $hubs) as $id => [$hub, $walk]) {
            $st->execute([$hub, $walk, $id]);
        }
    }

    // 搜尋用的 place 表：全部重新整理
    $pdo->exec('DELETE FROM place');
    $places = [];
    foreach (db_query('SELECT station_id, name_zh, search, city, lat, lng, hub_id FROM tra_station') ?? [] as $r) {
        $places[] = ['id' => "tra:{$r['station_id']}", 'name' => $r['name_zh'], 'search' => $r['search'], 'kind' => 'tra',
            'operator' => '臺鐵', 'line_names' => '', 'city' => $r['city'] ?? '', 'lat' => $r['lat'], 'lng' => $r['lng'], 'hub_id' => $r['hub_id']];
    }
    foreach (db_query('SELECT station_id, name_zh, search, lat, lng, hub_id FROM thsr_station') ?? [] as $r) {
        $places[] = ['id' => "thsr:{$r['station_id']}", 'name' => $r['name_zh'], 'search' => $r['search'], 'kind' => 'thsr',
            'operator' => '高鐵', 'line_names' => '', 'city' => '', 'lat' => $r['lat'], 'lng' => $r['lng'], 'hub_id' => $r['hub_id']];
    }
    $metroLines = [];
    foreach (db_query('SELECT ls.station_id, l.name_zh FROM metro_line_station ls JOIN metro_line l ON l.line_id = ls.line_id') ?? [] as $r) {
        $metroLines[$r['station_id']][$r['name_zh']] = true;
    }
    foreach (db_query('SELECT station_id, operator_id, code, name_zh, search, light_rail, lat, lng, hub_id FROM metro_station') ?? [] as $r) {
        $places[] = ['id' => "metro:{$r['operator_id']}:{$r['code']}", 'name' => $r['name_zh'], 'search' => $r['search'],
            'kind' => $r['light_rail'] ? 'lightrail' : 'metro', 'operator' => METRO_OPERATORS[$r['operator_id']] ?? $r['operator_id'],
            'line_names' => implode('、', array_keys($metroLines[$r['station_id']] ?? [])), 'city' => '',
            'lat' => $r['lat'], 'lng' => $r['lng'], 'hub_id' => $r['hub_id']];
    }
    foreach (db_query('SELECT station_id, name_zh, search, city, lat, lng, hub_id FROM bike_station') ?? [] as $r) {
        $places[] = ['id' => "bike:{$r['station_id']}", 'name' => $r['name_zh'], 'search' => $r['search'], 'kind' => 'bike',
            'operator' => 'YouBike', 'line_names' => '', 'city' => $r['city'], 'lat' => $r['lat'], 'lng' => $r['lng'], 'hub_id' => $r['hub_id']];
    }
    $busLines = [];
    foreach (db_query('SELECT rs.stop_id, r.name_zh FROM bus_route_stop rs JOIN bus_route r ON r.route_id = rs.route_id') ?? [] as $r) {
        $busLines[$r['stop_id']][$r['name_zh']] = true;
    }
    foreach (db_query('SELECT stop_id, name_zh, search, city, lat, lng, hub_id FROM bus_stop') ?? [] as $r) {
        $names = array_keys($busLines[$r['stop_id']] ?? []);
        usort($names, 'compare_line_names');
        $places[] = ['id' => "bus:{$r['stop_id']}", 'name' => $r['name_zh'], 'search' => $r['search'], 'kind' => 'bus',
            'operator' => '公車', 'line_names' => mb_substr(implode('、', $names), 0, 480), 'city' => $r['city'],
            'lat' => $r['lat'], 'lng' => $r['lng'], 'hub_id' => $r['hub_id']];
    }
    foreach ($multi as $h) {
        $places[] = ['id' => $h['hub_id'], 'name' => $h['name_zh'], 'search' => normalize($h['name_zh']), 'kind' => 'hub',
            'operator' => '轉乘站區', 'line_names' => '', 'city' => '', 'lat' => $h['lat'], 'lng' => $h['lng'], 'hub_id' => $h['hub_id']];
    }
    foreach (db_query('SELECT terminal_id, kind, name_zh, search, city, lat, lng FROM terminal') ?? [] as $r) {  // 機場、港口
        $places[] = ['id' => $r['terminal_id'], 'name' => $r['name_zh'], 'search' => $r['search'], 'kind' => $r['kind'],
            'operator' => $r['kind'] === 'air' ? '機場' : '港口', 'line_names' => '', 'city' => $r['city'] ?? '', 'lat' => $r['lat'], 'lng' => $r['lng'], 'hub_id' => null];
    }
    save_rows('place', ['id', 'name', 'search', 'kind', 'operator', 'line_names', 'city', 'lat', 'lng', 'hub_id'], $places);
    $pdo->commit();
    return count($hubs) . ' 個站區（' . count($multi) . ' 個有兩個以上軌道車站）、搜尋表 ' . count($places) . ' 個站點';
}

/** 公車路線排序：數字的照大小（203 在 284 前面），其他（紅2、藍36）排後面 */
function compare_line_names(string $a, string $b): int
{
    $ka = preg_match('/^(\d+)/', $a, $ma) ? [0, (int) $ma[1], $a] : [1, 0, $a];
    $kb = preg_match('/^(\d+)/', $b, $mb) ? [0, (int) $mb[1], $b] : [1, 0, $b];
    return $ka <=> $kb;
}

/** 主流程：回傳結束碼（0 = 成功） */
function seed_main(array $args = []): int
{
    $GLOBALS['TDX_PRIORITY'] = 'low';  // 讓網站的查詢先走
    $force = in_array('--force', $args, true);


    // 1. 等資料庫開好
    $pdo = null;
    for ($i = 0; $i < 40 && !$pdo; $i++) {
        $pdo = db();
        if (!$pdo) {
            say('等資料庫啟動中…');
            sleep(3);
        }
    }
    if (!$pdo) {
        say('連不上資料庫，結束');
        return 1;
    }
    db_run_file($pdo, seed_schema_path());
    say('資料表準備好了');

    if (!tdx_configured()) {
        say('沒有 TDX 金鑰（.env 的 TDX_CLIENT_ID、TDX_CLIENT_SECRET），先不建車站資料');
        state_write('seed', ['state' => '沒有 TDX 金鑰', 'done' => 0, 'total' => 0, 'log' => []]);
        return 0;
    }

    // ---------- 依序執行 ----------

    $steps = [['臺鐵車站', WEEK, 'step_tra'], ['高鐵車站', WEEK, 'step_thsr']];
    foreach (DB_METRO_OPERATORS as $op) {
        $steps[] = ['捷運 ' . (METRO_OPERATORS[$op] ?? $op), WEEK, fn() => step_metro($op)];
    }
    // 雙北先下載、先建好搜尋表，網站馬上能用；其他縣市再慢慢補，最後重建一次搜尋表
    $first = array_values(array_intersect(PRIORITY_CITIES, DB_CITIES));
    $rest = array_values(array_diff(DB_CITIES, PRIORITY_CITIES));
    $cityLabel = fn($c) => $c === INTERCITY ? '公路客運' : (CITY_NAMES[$c] ?? $c);
    $addCities = function (array $cities) use (&$steps, $cityLabel) {
        foreach ($cities as $city) {
            if (in_array($city, BIKE_CITIES, true)) {
                $steps[] = ['公共自行車 ' . $cityLabel($city), WEEK, fn() => step_bike($city)];
            }
            $steps[] = ['公車 ' . $cityLabel($city), MONTH, fn() => step_bus($city)];
        }
    };
    $addCities($first);
    $steps[] = ['轉乘站區與搜尋表', 0, 'step_hubs_and_places'];
    $addCities(array_merge($rest, DB_INTERCITY ? [INTERCITY] : []));
    $steps[] = ['機場與港口', MONTH, 'step_air_and_ports'];
    require_once __DIR__ . '/air_db.php';
    $steps[] = ['航空公司、機場、機型', MONTH, 'step_air_reference'];
    $steps[] = ['定期航班班表', WEEK, 'step_air_schedules'];
    if ($rest || DB_INTERCITY) {
        $steps[] = ['轉乘站區與搜尋表（全台）', 0, 'step_hubs_and_places'];
    }
    foreach (DB_METRO_OPERATORS as $op) {
        $steps[] = ['捷運出口 ' . (METRO_OPERATORS[$op] ?? $op), WEEK, fn() => step_metro_exits($op)];
    }
    foreach (array_merge($first, $rest, DB_INTERCITY ? [INTERCITY] : []) as $city) {
        $steps[] = ['公車首末班 ' . $cityLabel($city), MONTH, fn() => step_bus_hours($city)];
    }
    foreach (DB_METRO_OPERATORS as $op) {
        $steps[] = ['捷運路線模型 ' . (METRO_OPERATORS[$op] ?? $op), DAY, fn() => step_metro_model($op)];
    }

    $done = [];
    foreach (db_query('SELECT step, finished FROM seed_log') ?? [] as $r) {
        $done[$r['step']] = strtotime($r['finished']);
    }
    $progress = ['state' => '建置中', 'done' => 0, 'total' => count($steps), 'step' => '', 'log' => [], 'warnings' => [],
        'started' => iso_time(now_taipei())];
    $changed = false;
    foreach ($steps as [$label, $fresh, $fn]) {
        $progress['step'] = $label;
        state_write('seed', $progress);
        $isFinal = $fresh === 0;
        if (!$force && !$isFinal && isset($done[$label]) && time() - $done[$label] < $fresh) {
            $progress['log'][] = "{$label}：最近做過，跳過";
            $progress['done']++;
            continue;
        }
        if ($isFinal && !$changed && !$force && (int) (db_query('SELECT COUNT(*) AS n FROM place')[0]['n'] ?? 0) > 0) {
            $progress['log'][] = "{$label}：資料沒變，跳過";
            $progress['done']++;
            continue;
        }
        say("{$label}…");
        try {
            $result = $fn();
            $changed = true;
            db_save(db(), 'seed_log', ['step', 'finished', 'result'],
                [['step' => $label, 'finished' => date('Y-m-d H:i:s'), 'result' => mb_substr($result, 0, 250)]]);
            $progress['log'][] = "{$label}：$result";
            say("  $result");
        } catch (Throwable $e) {
            if (db()->inTransaction()) {
                db()->rollBack();
            }
            $progress['warnings'][] = "{$label}：" . $e->getMessage();
            say('  注意：' . $e->getMessage());
        }
        $progress['done']++;
    }
    $progress['state'] = $progress['warnings'] ? '完成（有部分資料沒抓到）' : '完成';
    $progress['step'] = '';
    $progress['finished'] = iso_time(now_taipei());
    state_write('seed', $progress);
    say($progress['state']);
        return 0;
}
