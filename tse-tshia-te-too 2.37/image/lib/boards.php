<?php
// 車站即時看板：點地圖上的車站或搜尋結果時顯示
// 臺鐵、高鐵：接下來的班次（含誤點）；捷運：每個方向下一班還有幾分；公車站：每條路線幾分鐘到站；YouBike：可借可還
require_once __DIR__ . '/places.php';
require_once __DIR__ . '/sheets.php';
require_once __DIR__ . '/rail.php';

const BOARD_ROWS = 12;

function place_board(string $id, ?array $hint = null): array
{
    $place = get_place($id);
    // 從路線頁點一站：TDX 的站牌代碼是「每條路線各一個」，只查這個代碼只會看到這一條路線。
    // 改成同名、400 公尺內的站牌合起來（馬路兩邊、所有經過的路線），像等公車 App 的站牌頁
    if (str_starts_with($id, 'bus:')) {
        $seed = $place ?? ($hint && isset($hint['name'], $hint['lat'], $hint['lon']) ? $hint : null);
        if ($seed) {
            [$group] = bus_group(bus_group_id((string) $seed['name'], (float) $seed['lat'], (float) $seed['lon']));
            if ($group) {
                $id = $group['id'];
                $place = $group;
            }
        }
    }
    // YouBike 站：地圖圖層上的站不一定在搜尋用的資料表裡（新設的站）；用站名、位置當站點，車數照樣查
    if (!$place && str_starts_with($id, 'bike:') && $hint && isset($hint['name'], $hint['lat'], $hint['lon'])) {
        $place = ['id' => $id, 'name' => (string) $hint['name'], 'kind' => 'bike', 'operator' => 'YouBike', 'lines' => [], 'city' => '',
            'lat' => (float) $hint['lat'], 'lon' => (float) $hint['lon']];
    }
    if (!$place) {
        throw new AppError('找不到這個站點', 404);
    }
    $parts = explode(':', $id);
    $kind = $parts[0];  // busgroup:… 也算公車
    $out = ['place' => $place, 'kind' => $kind, 'updated' => iso_time(now_taipei())];
    if ($kind === 'tra' || $kind === 'thsr') {
        $out['rail'] = rail_station_board($kind, $parts[1]);
    } elseif ($kind === 'metro') {
        $out['metro'] = metro_station_board($parts[1], $parts[2]);
    } elseif ($kind === 'bus' || $kind === 'busgroup') {
        try {
            $out['bus'] = bus_stop_board($id);
        } catch (AppError $e) {
            $out['bus'] = [];
            $out['error'] = $e->getMessage();
        }
        require_once __DIR__ . '/stopinfo.php';
        $out['transfers'] = stops_transfers([['id' => $place['id'], 'lat' => $place['lat'], 'lon' => $place['lon']]])[$place['id']] ?? [];
    } elseif ($kind === 'bike') {
        try {  // 車數讀不到也要打得開站點頁（站名、從這裡出發、平常的車數照樣有）
            $out['bike'] = bike_station_board($parts[1]);
        } catch (AppError $e) {
            $out['bike'] = null;
            $out['error'] = '即時車數暫時讀不到：' . $e->getMessage();
        }
    } elseif ($kind === 'air') {
        require_once __DIR__ . '/air.php';
        $out['air'] = airport_board($parts[1]);
        try {  // r12：今天定期班表的航點（飛往哪裡、各幾班、哪些航空公司）
            require_once __DIR__ . '/air_db.php';
            $out['air']['routes'] = array_slice(air_airport_routes($parts[1]), 0, 20);
        } catch (Throwable $e) {
        }
    } elseif ($kind === 'port') {
        require_once __DIR__ . '/ship.php';
        $out['port'] = port_board(substr($id, 5));
    }
    return $out;
}

/** 臺鐵、高鐵：從今天的時刻表找接下來停這站的車，加上即時誤點 */
function rail_station_board(string $system, string $station): array
{
    $model = rail_model($system);
    $live = $system === 'tra' ? rail_live($system) : [];
    $now = rail_now_min(now_taipei());
    $rows = [];
    foreach ($model['trains'] as $t) {
        foreach ($t['stops'] as $i => $s) {
            if ($s['id'] !== $station || $i === count($t['stops']) - 1) {
                continue;  // 終點站不算「出發」
            }
            $delay = $live[$t['no']]['delay'] ?? null;
            $est = $s['dep'] + ($delay ?? 0);
            if ($est < $now - 1 || $s['dep'] > $now + 240) {
                continue;
            }
            $rows[] = ['time' => rail_clock($s['dep']), 'est' => $delay ? rail_clock($est) : null, 'no' => $t['no'], 'type' => $t['type'],
                'to' => $t['to'], 'delay' => $delay, 'minutes' => (int) round($est - $now), 'sort' => $est];
        }
    }
    usort($rows, fn($a, $b) => $a['sort'] <=> $b['sort']);
    return array_map(function ($r) { unset($r['sort']); return $r; }, array_slice($rows, 0, BOARD_ROWS));
}

/** 捷運：這站每條線、每個方向接下來兩班車還有幾秒 */
/**
 * 捷運站看板（r12.1 加強）：
 *   directions：這一站每條線、每個方向一列——接下來三班的倒數、下一站、這一站的首末班、沒車時的狀態（首班幾點／末班已過）。
 *     營運路徑經過這一站就列（深夜沒車也列，不會只剩「目前沒有列車資料」）
 *   codes：同一站的所有站碼（台北車站 BL12、R10 一起看）
 *   exits：出口（電梯、手扶梯、地址）
 *   transfers：附近可以轉乘的（這一站本身的線不列）
 */
function metro_station_board(string $op, string $code): array
{
    require_once __DIR__ . '/stopinfo.php';
    require_once __DIR__ . '/catalog.php';  // runs_on_label
    $model = metro_model($op);
    $now = now_taipei();
    $nowS = (int) seconds_of_day($now);
    $codes = [$code];
    $name = db_query('SELECT name_zh FROM metro_station WHERE station_id = ?', ["$op-$code"], true)[0]['name_zh'] ?? null;
    if ($name !== null) {
        foreach (db_query('SELECT code FROM metro_station WHERE operator_id = ? AND name_zh = ?', [$op, $name], true) ?? [] as $r) {
            $codes[] = $r['code'];
        }
    }
    $codes = array_values(array_unique($codes));
    try {
        $board = metro_board($op, $now, $model);
    } catch (AppError $e) {
        $board = null;
    }
    $groups = [];
    foreach ($model['patterns'] as $p) {  // 經過這一站（不是終點站）的每個方向都列
        foreach ($codes as $c) {
            $m = array_search($c, $p['stations'], true);
            if ($m === false || $m === count($p['stations']) - 1) {
                continue;
            }
            $key = $p['line'] . '|' . $p['headsign'];
            $groups[$key] ??= ['line' => $p['line'], 'line_name' => $p['line_name'], 'color' => $p['color'], 'headsign' => $p['headsign'],
                'code' => $c, 'next' => $p['names'][$m + 1] ?? null, 'waits' => [], '_bands' => $p['bands'] ?? []];
        }
    }
    foreach (metro_estimate_trains($model, $board, $now) as $t) {
        $p = $model['patterns'][$t['k']];
        foreach ($codes as $c) {
            $m = array_search($c, $p['stations'], true);
            if ($m === false || $m === count($p['stations']) - 1 || $m < $t['j']) {
                continue;
            }
            $wait = $p['offsets'][$m][0] - metro_train_clock($p, $t);
            $key = $p['line'] . '|' . $p['headsign'];
            if ($wait >= 0 && isset($groups[$key])) {
                $groups[$key]['waits'][] = ['seconds' => (int) round($wait), 'live' => $t['source'] === 'live', 'src' => 'estimate'];
            }
        }
    }
    foreach ($board ?? [] as $row) {  // 看板上的時間比較準：同方向的用看板
        if (!in_array($row['station'] ?? null, $codes, true) || $row['eta'] === null) {
            continue;
        }
        foreach ($groups as &$g) {
            if ($g['headsign'] === ($row['headsign'] ?? null) || str_contains((string) ($row['headsign'] ?? ''), $g['headsign'])) {
                $age = max(0, $nowS - ($row['at'] ?? $nowS));
                $sec = ($row['source'] ?? '') === 'trtc' && $age <= 120;  // 只有北捷 API 的新鮮資料才到秒
                $g['waits'][] = ['seconds' => (int) max(0, $row['eta'] - $age), 'live' => true, 'board' => $sec, 'src' => $sec ? 'trtc' : 'board'];
            }
        }
        unset($g);
    }
    $weekday = (int) $now->format('N') - 1;
    foreach ($groups as &$g) {
        // 同一班車可能同時有推估和看板兩筆：60 秒內的當成同一班，留看板那筆
        usort($g['waits'], fn($a, $b) => [$a['seconds'], empty($a['board']) && $a['src'] === 'estimate'] <=> [$b['seconds'], empty($b['board']) && $b['src'] === 'estimate']);
        $kept = [];
        foreach ($g['waits'] as $w) {
            $last = end($kept);
            if ($last && abs($w['seconds'] - $last['seconds']) < 60) {
                if ($last['src'] === 'estimate' && $w['src'] !== 'estimate') {
                    $kept[count($kept) - 1] = $w;
                }
                continue;
            }
            $kept[] = $w;
        }
        // 現在大約幾分一班；已知的車不到三班時，照班距往後推（標成推估）
        $hw = null;
        foreach ($g['_bands'][$weekday] ?? [] as [$a, $b, $h]) {
            if ($nowS >= $a && $nowS < $b) {
                $hw = (int) $h;
            }
        }
        unset($g['_bands']);
        $g['headway_min'] = $hw ? max(1, (int) round($hw / 60)) : null;
        while ($hw && $kept && count($kept) < 3) {
            $kept[] = ['seconds' => end($kept)['seconds'] + $hw, 'live' => false, 'src' => 'estimate', 'headway' => true];
        }
        $g['waits'] = array_slice($kept, 0, 3);
        // 這一站、這個方向的首末班車
        $first = $last = null;
        foreach (db_query('SELECT destination, service_day, first_time, last_time FROM metro_first_last WHERE station_id = ? AND line_id = ?',
            ["$op-{$g['code']}", "$op-{$g['line']}"], true) ?? [] as $r) {
            $dayOk = $r['service_day'] === '' || runs_on_label($r['service_day'], $weekday);
            if ($dayOk && ($first === null || mb_strpos($g['headsign'], $r['destination']) !== false || mb_strpos($r['destination'], $g['headsign']) !== false)) {
                [$first, $last] = [$r['first_time'], $r['last_time']];
            }
        }
        $g['first'] = $first;
        $g['last'] = $last;
        [$state] = metro_service_state($nowS, $first, $last, null, false);
        $g['status'] = $g['waits'] ? 'running' : ($state === 'closed' ? 'closed' : 'unknown');
    }
    unset($g);
    $out = array_values($groups);
    usort($out, fn($a, $b) => [$a['line'], $a['headsign']] <=> [$b['line'], $b['headsign']]);
    $exits = [];
    $in = implode(',', array_fill(0, count($codes), '?'));
    foreach (db_query("SELECT exit_id, name_zh, description, elevator, escalator FROM metro_exit WHERE station_id IN ($in)",
        array_map(fn($c) => "$op-$c", $codes), true) ?? [] as $e) {
        $exits[] = ['id' => (string) $e['exit_id'], 'name' => $e['name_zh'], 'description' => $e['description'],
            'elevator' => (bool) $e['elevator'], 'escalator' => (bool) $e['escalator']];
    }
    usort($exits, fn($a, $b) => strnatcmp($a['id'], $b['id']));
    $pos = db_query('SELECT lat, lng FROM metro_station WHERE station_id = ?', ["$op-$code"], true)[0] ?? null;
    $transfers = $pos ? (stops_transfers([['id' => "$op-$code", 'lat' => (float) $pos['lat'], 'lon' => (float) $pos['lng']]],
        array_values(array_unique(array_map(fn($g) => "$op:{$g['line']}", $out))))["$op-$code"] ?? []) : [];
    return ['operator' => $op, 'operator_name' => METRO_OPERATORS[$op] ?? $op, 'codes' => $codes, 'directions' => $out,
        'exits' => $exits, 'transfers' => $transfers, 'live' => (bool) $board];
}

/** 公車站：每條路線（每個方向）的預估到站 */
function bus_stop_board(string $id): array
{
    if (str_starts_with($id, 'busgroup:')) {
        [, $uids] = bus_group($id);
    } else {
        $uids = [substr($id, 4)];
    }
    if (!$uids) {
        return [];
    }
    $city = city_of_uid($uids[0]);
    $rows = $city ? open_bus_stop_eta($city, $uids) : null;
    if ($rows === null && $city) {
        $filter = implode(' or ', array_map(fn($u) => "StopUID eq '" . str_replace("'", '', $u) . "'", array_slice($uids, 0, 20)));
        $path = $city === INTERCITY ? 'v2/Bus/EstimatedTimeOfArrival/InterCity' : "v2/Bus/EstimatedTimeOfArrival/City/$city";
        $raw = unwrap(tdx_cached($path, tdx_ttl(30, 60),
            ['params' => ['$filter' => $filter], 'key' => 'tdx:eta-stops:' . md5($filter), 'error_ttl' => 30]));
        $rows = array_map(fn($e) => ['route_id' => $e['RouteUID'] ?? '', 'route' => zh($e['RouteName'] ?? null), 'stop_id' => $e['StopUID'] ?? '',
            'direction' => (int) ($e['Direction'] ?? 0), 'seconds' => isset($e['EstimateTime']) ? (int) $e['EstimateTime'] : null,
            'status' => isset($e['StopStatus']) ? (int) $e['StopStatus'] : null,
            'next_time' => isset($e['NextBusTime']) ? substr((string) $e['NextBusTime'], 11, 5) : null,
            'plate' => in_array(trim((string) ($e['PlateNumb'] ?? '')), ['', '-1'], true) ? null : trim((string) $e['PlateNumb'])], $raw);
    }
    $ends = [];
    $ids = array_values(array_unique(array_column($rows ?? [], 'route_id')));
    if ($ids && db_ready()) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        foreach (db_query("SELECT route_id, departure, destination FROM bus_route WHERE route_id IN ($in)", $ids) ?? [] as $r) {
            $ends[$r['route_id']] = $r;
        }
    }
    $best = [];
    foreach ($rows ?? [] as $r) {  // 同一條路線同方向，留最快到的
        $key = $r['route_id'] . '|' . $r['direction'];
        $rank = fn($x) => $x['seconds'] ?? (1e7 + ($x['status'] ?? 9));
        if (!isset($best[$key]) || $rank($r) < $rank($best[$key])) {
            $best[$key] = $r;
        }
    }
    $out = [];
    $types = [];
    if (array_filter(array_column($best, 'plate'))) {  // 預估會來的車有車牌：附上車種（低地板…）
        require_once __DIR__ . '/stopinfo.php';
        $types = bus_vehicle_types($city);
    }
    foreach ($best as $r) {
        $e = $ends[$r['route_id']] ?? [];
        $row = ['route' => $r['route'], 'route_id' => $r['route_id'], 'city' => $city, 'direction' => (int) $r['direction'],
            'headsign' => (int) $r['direction'] === 1 ? ($e['departure'] ?? null) : ($e['destination'] ?? null),
            'seconds' => $r['seconds'], 'status' => $r['status'], 'next_time' => $r['next_time'] ?? null];
        if (!empty($r['plate'])) {
            $row['plate'] = $r['plate'];
            if (!empty($types[$r['plate']]['type'])) {
                $row['car_type'] = $types[$r['plate']]['type'];
            }
        }
        $out[] = $row;
    }
    usort($out, fn($a, $b) => [$a['seconds'] === null, $a['seconds'] ?? 0, $a['route']] <=> [$b['seconds'] === null, $b['seconds'] ?? 0, $b['route']]);
    return $out;
}

function bike_station_board(string $uid): ?array
{
    $city = city_of_uid($uid);
    if (!$city) {
        return null;
    }
    foreach (bike_stations($city)['features'] ?? [] as $f) {
        if ($f['properties']['id'] === $uid) {
            return $f['properties'];
        }
    }
    return null;
}
