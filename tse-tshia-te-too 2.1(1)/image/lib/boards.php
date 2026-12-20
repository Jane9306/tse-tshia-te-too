<?php
// 車站即時看板：點地圖上的車站或搜尋結果時顯示
// 臺鐵、高鐵：接下來的班次（含誤點）；捷運：每個方向下一班還有幾分；公車站：每條路線幾分鐘到站；YouBike：可借可還
require_once __DIR__ . '/places.php';
require_once __DIR__ . '/sheets.php';
require_once __DIR__ . '/rail.php';

const BOARD_ROWS = 12;

function place_board(string $id): array
{
    $place = get_place($id);
    if (!$place) {
        throw new AppError('找不到這個站點', 404);
    }
    $parts = explode(':', $id);
    $kind = $parts[0];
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
    } elseif ($kind === 'bike') {
        $out['bike'] = bike_station_board($parts[1]);
    } elseif ($kind === 'air') {
        require_once __DIR__ . '/air.php';
        $out['air'] = airport_board($parts[1]);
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
function metro_station_board(string $op, string $code): array
{
    $model = metro_model($op);
    $now = now_taipei();
    $nowS = seconds_of_day($now);
    try {
        $board = metro_board($op, $now, $model);
    } catch (AppError $e) {
        $board = null;
    }
    $groups = [];
    foreach (metro_estimate_trains($model, $board, $now) as $t) {
        $p = $model['patterns'][$t['k']];
        $m = array_search($code, $p['stations'], true);
        if ($m === false || $m === count($p['stations']) - 1 || $m < $t['j']) {
            continue;
        }
        $wait = $p['offsets'][$m][0] - metro_train_clock($p, $t);
        if ($wait < 0) {
            continue;
        }
        $key = $p['line'] . '|' . $p['headsign'];
        $groups[$key] ??= ['line' => $p['line'], 'line_name' => $p['line_name'], 'color' => $p['color'], 'headsign' => $p['headsign'], 'waits' => []];
        $groups[$key]['waits'][] = ['seconds' => (int) round($wait), 'live' => $t['source'] === 'live', 'src' => 'estimate'];
    }
    foreach ($board ?? [] as $row) {  // 看板上的時間比較準：同方向的第一班用看板
        if (($row['station'] ?? null) !== $code || $row['eta'] === null) {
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
    foreach ($groups as &$g) {
        usort($g['waits'], fn($a, $b) => $a['seconds'] <=> $b['seconds']);
        $g['waits'] = array_slice($g['waits'], 0, 2);
    }
    unset($g);
    $out = array_values($groups);
    usort($out, fn($a, $b) => [$a['line'], $a['headsign']] <=> [$b['line'], $b['headsign']]);
    return ['operator' => $op, 'operator_name' => METRO_OPERATORS[$op] ?? $op, 'directions' => $out];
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
            'next_time' => isset($e['NextBusTime']) ? substr((string) $e['NextBusTime'], 11, 5) : null], $raw);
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
    foreach ($best as $r) {
        $e = $ends[$r['route_id']] ?? [];
        $out[] = ['route' => $r['route'], 'route_id' => $r['route_id'], 'city' => $city, 'direction' => (int) $r['direction'],
            'headsign' => (int) $r['direction'] === 1 ? ($e['departure'] ?? null) : ($e['destination'] ?? null),
            'seconds' => $r['seconds'], 'status' => $r['status'], 'next_time' => $r['next_time'] ?? null];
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
