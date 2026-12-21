<?php
// 路線詳細頁的資料：公車整條路線（像「等公車」App：每站幾分鐘到站、公車在哪）、捷運整條線（像北捷 App：每站雙向倒數、列車位置、車廂擁擠度）
require_once __DIR__ . '/transit.php';
require_once __DIR__ . '/metro.php';

/** 市區公車 City/{縣市}，公路客運 InterCity */
function bus_path(string $kind, string $city, string $route): string
{
    $r = rawurlencode($route);
    return $city === 'InterCity' ? "v2/Bus/$kind/InterCity/$r" : "v2/Bus/$kind/City/$city/$r";
}

/** 一站的到站資訊整理成一樣的格式 */
function sheet_stop(array $s, ?int $seconds, ?int $status, ?string $next, array $buses): array
{
    return ['id' => $s['id'], 'name' => $s['name'], 'lon' => $s['lon'], 'lat' => $s['lat'],
        'seconds' => $seconds, 'status' => $status, 'next_time' => $next, 'buses' => $buses];
}

/** 公車路線兩個方向、每一站的預估到站 */
function bus_operator(string $routeId): ?string
{
    $r = $routeId !== '' ? db_query('SELECT o.name_zh FROM bus_route r JOIN operator o ON o.operator_id = r.operator_id WHERE r.route_id = ?', [$routeId], true) : null;
    return $r[0]['name_zh'] ?? null;
}

function bus_sheet(string $city, string $routeId, string $routeName, string $stop = ''): array
{
    $sheet = null;
    $err = null;
    $tries = bus_sheet_candidates($city, $routeId, $routeName, $stop);
    // 只有名稱時先找「名稱完全一樣」的縣市；都沒有才退回原本的做法（第一個縣市裡最像的那條）
    if ($tries && $tries[0][1] === '') {
        $tries = array_merge(array_map(fn($t) => [$t[0], '', true], $tries), [[$tries[0][0], '', false]]);
    }
    foreach ($tries as $t) {
        try {
            $sheet = bus_sheet_data($t[0], $t[1], $routeName, $t[2] ?? false);
            break;
        } catch (AppError $e) {  // 這個縣市沒有這條路線：試下一個
            if ($e->status !== 404) {
                throw $e;
            }
            $err = $e;
        }
    }
    if (!$sheet) {
        throw new AppError("找不到 {$routeName} 的站牌資料", $err ? $err->status : 404);
    }
    $city = $sheet['city'];
    $sheet['operator'] = bus_operator((string) $sheet['route_id']);
    try {
        $sheet['timetable'] = bus_timetable($city, (string) $sheet['route_id']);
    } catch (Throwable $e) {
        $sheet['timetable'] = null;
    }
    return $sheet;
}

/**
 * 這條公車在哪個縣市（TDX 依「主管縣市」分，例如新店客運 906 跑在臺北市，資料卻在新北市）：
 *   有 RouteUID：看代碼開頭（TPE、NWT…、THB 是公路客運）
 *   只有名稱（從規劃結果點進來）：資料庫裡同名的路線，經過上車站的優先，再來是離這個縣市近的
 *   資料庫沒有：這個縣市和附近兩個縣市依序試
 * 回傳 [[縣市, RouteUID 或 ''], ...]
 */
function bus_sheet_candidates(string $city, string $routeId, string $routeName, string $stop = ''): array
{
    if ($routeId !== '') {
        $c = str_starts_with($routeId, 'THB') ? INTERCITY : (array_search(substr($routeId, 0, 3), CITY_PREFIX, true) ?: $city);
        return [[$c, $routeId]];
    }
    require_once __DIR__ . '/legshape.php';
    $near = function (string $c) use ($city): float {
        if (in_array($c, city_group($city), true)) {  // 雙北：臺北市、新北市一樣優先
            return -1;
        }
        if (!isset(CITY_CENTERS[$c], CITY_CENTERS[$city])) {
            return 0.5;  // 公路客運：排在附近縣市後面
        }
        [$a, $b] = [CITY_CENTERS[$c], CITY_CENTERS[$city]];
        return hypot($a[0] - $b[0], $a[1] - $b[1]);
    };
    $rows = db_query('SELECT route_id, city FROM bus_route WHERE name_zh = ?', [$routeName], true) ?? [];
    if ($rows) {
        $hits = [];
        if ($stop !== '' && count($rows) > 1) {  // 好幾個縣市都有同名路線：經過上車站的那條
            $ids = array_column($rows, 'route_id');
            $want = normalize($stop);
            $r = db_query('SELECT DISTINCT rs.route_id, s.name_zh FROM bus_route_stop rs JOIN bus_stop s ON s.stop_id = rs.stop_id
                WHERE rs.route_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids, true) ?? [];
            foreach ($r as $x) {
                if (normalize($x['name_zh']) === $want) {
                    $hits[$x['route_id']] = true;
                }
            }
        }
        usort($rows, fn($a, $b) => [isset($hits[$a['route_id']]) ? 0 : 1, $near($a['city'])] <=> [isset($hits[$b['route_id']]) ? 0 : 1, $near($b['city'])]);
        $out = array_map(fn($r) => [$r['city'], $r['route_id']], array_slice($rows, 0, 4));
        return $out;
    }
    $cities = array_keys(CITY_CENTERS);
    usort($cities, fn($a, $b) => $near($a) <=> $near($b));
    return array_map(fn($c) => [$c, ''], array_slice(array_values(array_unique(array_merge([$city], city_group($city), $cities))), 0, 3));
}

/**
 * 公車的發車時刻表（起點站）：TDX 的班表有兩種寫法——
 *   Timetables：一班一班列出時間（例如 06:00、06:20…）
 *   Frequencys：只寫「幾點到幾點、幾分一班」
 * 回傳 [方向 => [['day' => '平日', 'times' => [...]] 或 ['day' => '平日', 'bands' => [['06:00','09:00',5,8], ...]]]]
 * 用整個縣市的班表（建資料庫時已經下載、存檔一個月），不會多用 TDX 次數。
 */
function bus_timetable(string $city, string $routeId): ?array
{
    if ($routeId === '') {
        return null;
    }
    require_once __DIR__ . '/catalog.php';  // service_day_label、hhmm
    // v2：每組多帶 days（哪幾天有開），前端用台灣今天是星期幾選，不靠文字猜
    return cache_get("bus-timetable:v3:$routeId", DAY, function () use ($city, $routeId) {
        $raw = tdx_optional($city === INTERCITY ? 'v2/Bus/Schedule/InterCity' : "v2/Bus/Schedule/City/$city", MONTH);
        $out = [];
        foreach ($raw as $r) {
            if (($r['RouteUID'] ?? null) !== $routeId && ($r['SubRouteUID'] ?? null) !== $routeId) {
                continue;
            }
            $dir = to_int($r['Direction'] ?? null, 0) === 1 ? 1 : 0;
            foreach ($r['Timetables'] ?? [] as $trip) {
                $stops = $trip['StopTimes'] ?? [];
                usort($stops, fn($a, $b) => to_int($a['StopSequence'] ?? 0, 0) <=> to_int($b['StopSequence'] ?? 0, 0));
                $t = $stops ? hhmm($stops[0]['DepartureTime'] ?? $stops[0]['ArrivalTime'] ?? null) : null;
                if ($t) {
                    $day = service_day_label($trip['ServiceDay'] ?? []);
                    $out[$dir][$day]['times'][$t] = true;
                    if (($trip['IsLowFloor'] ?? null) === true || ($trip['IsLowFloor'] ?? null) === 1 || ($trip['IsLowFloor'] ?? null) === '1') {
                        $out[$dir][$day]['low'][$t] = true;  // 這一班排的是低地板公車
                    }
                    foreach (service_day_set($trip['ServiceDay'] ?? []) as $d) {
                        $out[$dir][$day]['days'][$d] = true;
                    }
                }
            }
            foreach ($r['Frequencys'] ?? [] as $f) {
                $start = hhmm($f['StartTime'] ?? null);
                $end = hhmm($f['EndTime'] ?? null);
                $min = is_numeric($f['MinHeadwayMins'] ?? null) ? (int) $f['MinHeadwayMins'] : null;
                $max = is_numeric($f['MaxHeadwayMins'] ?? null) ? (int) $f['MaxHeadwayMins'] : $min;
                if ($start && $end && ($min || $max)) {
                    $day = service_day_label($f['ServiceDay'] ?? []);
                    $out[$dir][$day]['bands']["$start-$end"] = [$start, $end, $min ?? $max, $max ?? $min];
                    foreach (service_day_set($f['ServiceDay'] ?? []) as $d) {
                        $out[$dir][$day]['days'][$d] = true;
                    }
                }
            }
        }
        if (!$out) {
            return null;
        }
        $result = [];
        foreach ($out as $dir => $days) {
            foreach ($days as $day => $g) {
                $set = array_keys($g['days'] ?? []);
                sort($set);
                $row = ['day' => $day, 'days' => $set ?: service_day_set_from_label($day)];
                if (!empty($g['times'])) {
                    $times = array_keys($g['times']);
                    usort($times, fn($a, $b) => bus_clock_order($a) <=> bus_clock_order($b));
                    $row['times'] = $times;
                    if (!empty($g['low'])) {
                        $row['low'] = array_values(array_filter($times, fn($t) => isset($g['low'][$t])));
                    }
                }
                if (!empty($g['bands'])) {
                    $bands = array_values($g['bands']);
                    usort($bands, fn($a, $b) => bus_clock_order($a[0]) <=> bus_clock_order($b[0]));
                    $row['bands'] = $bands;
                }
                $result[$dir][] = $row;
            }
            // 週一開的排前面，同一天開的：天數多的（每日）排後面；看不出哪天的放最後
            usort($result[$dir], fn($a, $b) => [$a['days'][0] ?? 9, count($a['days'])] <=> [$b['days'][0] ?? 9, count($b['days'])]);
        }
        return $result;
    });
}

/** 凌晨 0～3 點的班次排在最後面 */
function bus_clock_order(string $t): int
{
    [$h, $m] = array_map('intval', explode(':', $t) + [0, 0]);
    return ($h < 4 ? $h + 24 : $h) * 60 + $m;
}

function bus_sheet_data(string $city, string $routeId, string $routeName, bool $exact = false): array
{
    $open = $city !== 'InterCity' ? open_bus_route_rows($city, $routeName, $routeId ?: null, null) : null;
    if ($open) {
        [$rid, $rows, $atStops] = $open;
        $net = open_bus_network($city);
        $num = (int) substr($rid, strlen($net['prefix']));
        $info = $net['routes'][$num] ?? [];
        $dirs = [];
        foreach ([0, 1] as $d) {
            $list = array_values(array_filter($rows, fn($r) => (int) $r['direction'] === $d));
            usort($list, fn($a, $b) => $a['sequence'] <=> $b['sequence']);
            if (!$list) {
                continue;
            }
            $stops = [];
            foreach ($list as $r) {
                $s = $net['stops'][(int) substr($r['stop_id'], strlen($net['prefix']))] ?? null;
                if (!$s || $s['lon'] === null) {
                    continue;
                }
                $plates = array_map(fn($p) => ['plate' => $p, 'at' => true], $atStops[$d][$r['stop_id']] ?? []);
                $stops[] = sheet_stop(['id' => $r['stop_id'], 'name' => $r['stop'], 'lon' => $s['lon'], 'lat' => $s['lat']],
                    $r['seconds'] === null ? null : (int) $r['seconds'], $r['status'] === null ? null : (int) $r['status'], $r['next_time'], $plates);
            }
            $dirs[] = ['direction' => $d, 'headsign' => end($stops)['name'] ?? '', 'stops' => $stops, 'shape' => null];
        }
        bus_sheet_enrich($dirs, $city, $info['name'] ?? $routeName);
        return ['route' => $info['name'] ?? $routeName, 'route_id' => $rid, 'city' => $city, 'from' => $info['from'] ?? null,
            'to' => $info['to'] ?? null, 'directions' => $dirs, 'updated' => iso_time(now_taipei()), 'source' => 'open'];
    }

    $raw = tdx_cached(bus_path('StopOfRoute', $city, $routeName), WEEK);
    if ($routeId === '') {  // 從行程點進來只有路線名稱：用名稱找出路線代碼（名稱完全一樣的優先）
        $routeId = bus_route_uid_by_name($raw, $routeName, $exact);
        if ($routeId === '') {
            throw new AppError('找不到這條路線的站牌', 404);
        }
    }
    $live = fn($kind) => tdx_optional_live(bus_path($kind, $city, $routeName));
    $eta = $live('EstimatedTimeOfArrival');
    $near = $live('RealTimeNearStop');
    try {
        $shapes = tdx_cached(bus_path('Shape', $city, $routeName), MONTH, ['error_ttl' => 1800]);
    } catch (AppError $e) {
        $shapes = [];
    }
    $dirs = [];
    $variants = [];
    foreach ([0, 1] as $d) {
        $stops = pick_route_stops($raw, $routeId, $d);
        if (!$stops) {
            continue;
        }
        foreach (pick_route_variants($raw, $routeId, $d, $stops) as $v) {
            $variants[] = [$d, $v];
        }
        $byStop = [];
        foreach ($eta as $e) {
            if (($e['RouteUID'] ?? $routeId) === $routeId && (int) ($e['Direction'] ?? 0) === $d) {
                $byStop[$e['StopUID'] ?? ''] = $e;
            }
        }
        $buses = [];
        foreach ($near as $n) {
            if (($n['RouteUID'] ?? $routeId) === $routeId && (int) ($n['Direction'] ?? 0) === $d && !empty($n['PlateNumb'])) {
                $buses[$n['StopUID'] ?? ''][] = ['plate' => $n['PlateNumb'], 'at' => (int) ($n['A2EventType'] ?? 1) === 1];
            }
        }
        $out = [];
        foreach ($stops as $s) {
            $e = $byStop[$s['id']] ?? null;
            $next = isset($e['NextBusTime']) ? substr((string) $e['NextBusTime'], 11, 5) : null;
            $row = sheet_stop($s, isset($e['EstimateTime']) ? (int) $e['EstimateTime'] : null,
                isset($e['StopStatus']) ? (int) $e['StopStatus'] : null, $next ?: null, $buses[$s['id']] ?? []);
            $plate = trim((string) ($e['PlateNumb'] ?? ''));
            if ($plate !== '' && $plate !== '-1') {  // 預估會到這一站的那台車
                $row['plate'] = $plate;
            }
            $out[] = $row;
        }
        $dirs[] = ['direction' => $d, 'headsign' => end($out)['name'] ?? '', 'stops' => $out, 'shape' => pick_route_shape($shapes, $routeId, $d)];
    }
    // r12：附屬路線（區間車終點不同、繞駛）另外一個分頁，站序、到站時間照它自己的站
    foreach ($variants as [$d, $v]) {
        $byStop = [];
        foreach ($eta as $e) {
            if (($e['RouteUID'] ?? $routeId) === $routeId && (int) ($e['Direction'] ?? 0) === $d) {
                $byStop[$e['StopUID'] ?? ''] = $e;
            }
        }
        $out = [];
        foreach ($v['stops'] as $st) {
            $e = $byStop[$st['id']] ?? null;
            $next = isset($e['NextBusTime']) ? substr((string) $e['NextBusTime'], 11, 5) : null;
            $out[] = sheet_stop($st, isset($e['EstimateTime']) ? (int) $e['EstimateTime'] : null, isset($e['StopStatus']) ? (int) $e['StopStatus'] : null, $next ?: null, []);
        }
        $dirs[] = ['direction' => $d, 'headsign' => end($out)['name'] ?? '', 'label' => $v['label'], 'variant' => true, 'stops' => $out, 'shape' => null];
    }
    if (!$dirs) {
        throw new AppError('找不到這條路線的站牌', 404);
    }
    bus_sheet_enrich($dirs, $city, $routeName);
    return ['route' => $routeName, 'route_id' => $routeId, 'city' => $city, 'from' => $dirs[0]['stops'][0]['name'] ?? null,
        'to' => $dirs[0]['headsign'], 'directions' => $dirs, 'updated' => iso_time(now_taipei()), 'source' => 'tdx'];
}

/**
 * r12：路線頁每一站加上
 *   transfers：附近可以轉乘的（捷運各線、臺鐵、高鐵、機場、YouBike…）
 *   buses[]：時速、車種（低地板…）；plate：預估會來這一站的車（車種一起附上）
 */
function bus_sheet_enrich(array &$dirs, string $city, string $routeName): void
{
    require_once __DIR__ . '/stopinfo.php';
    $plates = [];
    $all = [];
    foreach ($dirs as $d) {
        foreach ($d['stops'] as $st) {
            $all[] = $st;
            foreach ($st['buses'] as $b) {
                $plates[$b['plate']] = true;
            }
            if (!empty($st['plate'])) {
                $plates[$st['plate']] = true;
            }
        }
    }
    try {
        $veh = bus_live_vehicles($city, $routeName, (bool) $plates);
    } catch (Throwable $e) {
        $veh = [];
    }
    $tr = stops_transfers($all);
    foreach ($dirs as &$d) {
        foreach ($d['stops'] as &$st) {
            foreach ($st['buses'] as &$b) {
                $b += bus_vehicle_fields($veh[$b['plate']] ?? null);
            }
            unset($b);
            if (!empty($st['plate']) && ($f = bus_vehicle_fields($veh[$st['plate']] ?? null))) {
                $st['plate_info'] = $f;
            }
            if (isset($tr[(string) $st['id']])) {
                $st['transfers'] = $tr[(string) $st['id']];
            }
        }
        unset($st);
    }
    unset($d);
}

/** 即時資料：抓不到就當沒有（路線頁還是可以顯示站牌） */
function tdx_optional_live(string $path): array
{
    try {
        return unwrap(tdx_cached($path, tdx_ttl(30, 60), ['error_ttl' => 30]));
    } catch (AppError $e) {
        return [];
    }
}

/** 列車在路線上的「時間位置」：從起點出發後第幾秒 */
function metro_train_clock(array $p, array $t): float
{
    $o = $p['offsets'];
    if ($t['i'] === $t['j']) {
        return $o[$t['i']][0];
    }
    return $o[$t['i']][1] + $t['frac'] * ($o[$t['j']][0] - $o[$t['i']][1]);
}

/** 捷運一條線：兩個方向的車站、每站下一班車還有幾秒、列車位置、車廂擁擠度 */
/** 一條捷運、輕軌線沿著軌道的形狀（依站序接起來）；接不起來回傳 null */
function metro_line_track(string $op, string $line, array $coords): ?array
{
    if (count($coords) < 2) {
        return null;
    }
    require_once __DIR__ . '/legshape.php';
    $shapes = metro_shapes($op);
    $key = 'metrotrack:' . md5(json_encode([$op, $line, $coords, count($shapes), array_column($shapes, 'LineID')]));
    $hit = cache_peek($key, WEEK);
    if ($hit !== null) {
        return $hit['shape'];
    }
    $mine = $all = [];
    foreach ($shapes as $s) {
        foreach (parse_wkt_lines($s['Geometry'] ?? null) as $l) {
            $all[] = $l;
            if ((string) ($s['LineID'] ?? $s['LineNo'] ?? '') === $line) {
                $mine[] = $l;
            }
        }
    }
    foreach ([$mine, $all] as $set) {
        if ($set) {
            [$shape, $ratio] = chain_on(new TrackSnapper($set), $coords);
            if ($ratio >= 0.6) {
                cache_put($key, ['shape' => $shape]);  // 只存接得起來的；接不起來下次再試
                return $shape;
            }
        }
    }
    return null;
}

function metro_patterns_for_line(array $model, string $op, string $line): array
{
    $pats = array_filter($model['patterns'], fn($p) => $p['line'] === $line);
    if ($pats) {
        return $pats;
    }
    $pats = array_filter($model['patterns'], fn($p) => strcasecmp($p['line'], $line) === 0
        || ($p['line'] !== '' && (stripos($p['line'], $line) === 0 || stripos($line, $p['line']) === 0)));
    if ($pats) {
        return $pats;
    }
    $mine = array_flip(array_column(db_query('SELECT station_id FROM metro_line_station WHERE line_id = ?', ["$op-$line"], true) ?? [], 'station_id'));
    if ($mine) {
        $pats = array_filter($model['patterns'], function ($p) use ($mine) {
            $hit = count(array_filter($p['stations'], fn($s) => isset($mine[$s])));
            return $hit >= max(2, count($p['stations']) / 2);
        });
        if ($pats) {
            return $pats;
        }
    }
    $lines = array_unique(array_column($model['patterns'], 'line'));
    return count($lines) === 1 ? $model['patterns'] : [];
}

/**
 * 一條線有分岔時（中和新蘆線的迴龍、蘆洲；淡水信義線的新北投；松山新店線的小碧潭），每一段各自是一個「支線」：
 * 站數最多的營運路線先當第一個支線；其他路線的站如果全部都在已經有的支線裡（區間車、折返車）就不另外算。
 * 每個支線的兩端，跟其他支線共用的那一端寫前面：「南勢角－迴龍」「南勢角－蘆洲」「北投－新北投」。
 */
function metro_line_branches(array $pats): array
{
    uasort($pats, fn($a, $b) => count($b['stations']) <=> count($a['stations']));
    $reps = [];
    foreach ($pats as $p) {
        $set = array_flip($p['stations']);
        foreach ($reps as $r) {
            if (!array_diff_key($set, $r['set'])) {
                continue 2;  // 已經被某個支線包含
            }
        }
        $reps[] = ['p' => $p, 'set' => $set];
    }
    foreach ($reps as $i => &$r) {  // 跟其他支線共用的那一端放前面
        $first = $r['p']['stations'][0];
        $last = end($r['p']['stations']);
        $shared = fn($sid) => (bool) array_filter($reps, fn($o, $j) => $j !== $i && isset($o['set'][$sid]), ARRAY_FILTER_USE_BOTH);
        if (!$shared($first) && $shared($last)) {
            $p = $r['p'];
            $r['p'] = ['stations' => array_reverse($p['stations']), 'names' => array_reverse($p['names']), 'coords' => array_reverse($p['coords'])] + $p;
        }
    }
    unset($r);
    return $reps;
}

function metro_line_sheet(string $op, string $line): array
{
    $model = metro_model($op);
    $now = now_taipei();
    $pats = metro_patterns_for_line($model, $op, $line);
    if (!$pats) {
        throw new AppError('找不到這條路線', 404);
    }
    $board = null;
    try {
        $board = metro_board($op, $now, $model);
    } catch (AppError $e) {
    }
    $trains = metro_estimate_trains($model, $board, $now);
    $built = [];
    foreach (metro_line_branches($pats) as $rep) {
        $built[] = metro_branch_sheet($op, $line, $pats, $rep['p'], $rep['set'], $board, $trains, $now);
    }
    $info = $built[0]['info'];
    $out = ['operator' => $op, 'operator_name' => METRO_OPERATORS[$op] ?? $op, 'line' => $line, 'name' => $info['line_name'],
        'color' => $info['color'], 'directions' => $built[0]['directions'], 'live' => (bool) $board, 'updated' => iso_time($now)];
    if (count($built) > 1) {  // 有分岔：前端先選支線、再選方向
        $out['branches'] = array_map(fn($b) => ['label' => $b['label'], 'directions' => $b['directions']], $built);
    }
    // r12：每一站可以轉乘的（別條捷運線、臺鐵、高鐵、機場、YouBike）；這條線本身不列
    require_once __DIR__ . '/stopinfo.php';
    $all = [];
    foreach ($built as $b) {
        foreach ($b['directions'] as $d) {
            foreach ($d['stations'] as $st) {
                $all[$st['id']] = ['id' => $st['id'], 'lat' => $st['lat'], 'lon' => $st['lon']];
            }
        }
    }
    $tr = stops_transfers(array_values($all), ["$op:$line"]);
    if ($tr) {
        $add = function (array $dirs) use ($tr) {
            foreach ($dirs as &$d) {
                foreach ($d['stations'] as &$st) {
                    if (isset($tr[(string) $st['id']])) {
                        $st['transfers'] = $tr[(string) $st['id']];
                    }
                }
                unset($st);
            }
            unset($d);
            return $dirs;
        };
        $out['directions'] = $add($out['directions']);
        foreach ($out['branches'] ?? [] as $k => $b) {
            $out['branches'][$k]['directions'] = $add($b['directions']);
        }
    }
    return $out;
}

/** 一個支線（一段沒有分岔的路線）的兩個方向：各站下一班、列車位置、首末班、班距 */
function metro_branch_sheet(string $op, string $line, array $pats, array $main, array $set, ?array $board, array $trains, DateTimeImmutable $now): array
{
    $nowS = seconds_of_day($now);
    $index = [array_flip($main['stations']), array_flip(array_reverse($main['stations']))];
    $dirs = [];
    foreach ([0, 1] as $d) {
        $ids = $d === 0 ? $main['stations'] : array_reverse($main['stations']);
        $names = $d === 0 ? $main['names'] : array_reverse($main['names']);
        $coords = $d === 0 ? $main['coords'] : array_reverse($main['coords']);
        $dirs[$d] = ['headsign' => end($names), 'stations' => array_map(fn($id, $n, $c) => ['id' => $id, 'name' => $n, 'lon' => $c[0], 'lat' => $c[1],
            'eta' => null], $ids, $names, $coords), 'trains' => []];
    }
    $shape = metro_line_track($op, $line, $main['coords']);  // 沿著軌道畫，不是站和站之間拉直線
    if ($shape) {
        $dirs[0]['shape'] = $shape;
        $dirs[1]['shape'] = array_reverse($shape);
    }

    $eta = [[], []];
    $live = [[], []];  // 這一站的時間是看板（北捷列車到站資訊）給的，秒數準
    foreach ($trains as $t) {
        if (!isset($pats[$t['k']])) {
            continue;
        }
        $p = $pats[$t['k']];
        // 開往別的支線的車不算（往蘆洲的車不能載你到迴龍）；從別的支線開過來、往這個支線的車要算（蘆洲來的車也會停共用段的站）
        if (!isset($set[end($p['stations'])])) {
            continue;
        }
        $onMe = array_values(array_filter($p['stations'], fn($sid) => isset($set[$sid])));
        if (count($onMe) < 2) {
            continue;
        }
        $d = $index[0][$onMe[0]] > $index[0][end($onMe)] ? 1 : 0;
        $ia = $index[$d][$p['stations'][$t['i']]] ?? null;
        $ib = $index[$d][$p['stations'][$t['j']]] ?? null;
        if ($ia !== null && $ib !== null) {  // 車在這個支線上才畫車頭；還在別的支線上的只算到站時間
            $dirs[$d]['trains'][] = ['pos' => round($ia + $t['frac'] * ($ib - $ia), 3), 'at' => $t['i'] === $t['j'], 'next' => $ib,
                'headsign' => $p['headsign'], 'source' => $t['source'], 'crowd' => null];
        }
        $clock = metro_train_clock($p, $t);
        for ($m = $t['j']; $m < count($p['stations']); $m++) {  // 這班車到後面每一站還要多久
            $im = $index[$d][$p['stations'][$m]] ?? null;
            $wait = $p['offsets'][$m][0] - $clock;
            if ($im !== null && $wait >= 0 && (!isset($eta[$d][$im]) || $wait < $eta[$d][$im])) {
                $eta[$d][$im] = $wait;
            }
        }
    }
    // 看板有寫的話用看板（比推估準）；終點站不在這個支線上的（往別的支線）不算
    foreach ($board ?? [] as $row) {
        $sid = $row['station'] ?? null;
        $dest = $row['dest'] ?? null;
        foreach ([0, 1] as $d) {
            $is = $index[$d][$sid] ?? null;
            $idest = $index[$d][$dest] ?? null;
            if ($is === null || $idest === null || $idest < $is || $row['eta'] === null) {
                continue;
            }
            $age = max(0, $nowS - ($row['at'] ?? $nowS));
            $wait = max(0, $row['eta'] - $age);
            // 秒級倒數只給北捷 API 的新鮮資料；TDX 看板是「幾分鐘」，不可以假裝到秒
            $src = ($row['source'] ?? '') === 'trtc' && $age <= 120 ? 'trtc' : 'board';
            if (!isset($eta[$d][$is]) || ($row['full'] ?? false) || $wait < $eta[$d][$is] || empty($live[$d][$is])) {
                $eta[$d][$is] = $wait;
                $live[$d][$is] = $src;
            }
        }
    }
    foreach ([0, 1] as $d) {
        foreach ($eta[$d] as $i => $w) {
            $dirs[$d]['stations'][$i]['eta'] = (int) round($w);
            $dirs[$d]['stations'][$i]['eta_live'] = ($live[$d][$i] ?? null) === 'trtc';
            $dirs[$d]['stations'][$i]['eta_src'] = $live[$d][$i] ?? 'estimate';  // trtc 秒級、board 分鐘級、estimate 依時刻表或班距推估
        }
        usort($dirs[$d]['trains'], fn($a, $b) => $a['pos'] <=> $b['pos']);
    }
    if ($op === 'TRTC') {
        metro_attach_crowd($dirs, trtc_crowd());
        try {  // 平常這個時候多擠（背景記錄的統計）
            require_once __DIR__ . '/history.php';
            $typical = crowd_typical(array_column($dirs[0]['stations'], 'id'), $now);
            foreach ([0, 1] as $d) {
                $first = $dirs[$d]['stations'][0]['id'];
                $last = end($dirs[$d]['stations'])['id'];
                $cid = strnatcmp($last, $first) < 0 ? '1' : '2';
                foreach ($dirs[$d]['stations'] as &$st) {
                    $st['typical'] = $typical[$st['id'] . '|' . $cid] ?? null;
                }
                unset($st);
            }
        } catch (Throwable $e) {
        }
    }
    $info = $main;
    // 每個方向：起點站的首末班車、現在大約幾分一班
    $weekday = (int) $now->format('N') - 1;
    foreach ([0, 1] as $d) {
        $firstId = $dirs[$d]['stations'][0]['id'];
        $rows = db_query('SELECT destination, service_day, first_time, last_time FROM metro_first_last WHERE station_id = ?', ["$op-$firstId"], true) ?? [];
        $pick = null;
        foreach ($rows as $r) {
            $dayOk = in_array($r['service_day'], [$weekday >= 5 ? '假日' : '平日', '每日', ''], true) || str_contains($r['service_day'], '日');
            if ($dayOk && ($pick === null || mb_strpos($dirs[$d]['headsign'], $r['destination']) !== false)) {
                $pick = $r;
            }
        }
        $dirs[$d]['first_train'] = $pick['first_time'] ?? null;
        $dirs[$d]['last_train'] = $pick['last_time'] ?? null;
        $band = null;
        foreach ($info['bands'][$weekday] ?? [] as [$a, $b, $hw]) {
            if ($nowS >= $a && $nowS < $b) {
                $band = $hw;
            }
        }
        $dirs[$d]['headway_min'] = $band ? max(1, (int) round($band / 60)) : null;
        $dirs[$d]['headway_assumed'] = (bool) ($info['assumed_bands'] ?? false);
        $dirs[$d]['origin'] = $dirs[$d]['stations'][0]['name'] ?? null;  // 首末班是這一站（起站）的發車時間
        [$dirs[$d]['service'], $dirs[$d]['service_basis']] = metro_service_state($nowS, $dirs[$d]['first_train'], $dirs[$d]['last_train'], $band,
            (bool) ($info['assumed_bands'] ?? false));
        $dirs[$d]['has_eta'] = count(array_filter($dirs[$d]['stations'], fn($st) => $st['eta'] !== null)) > 0;
    }
    return ['info' => $info, 'label' => $main['names'][0] . '－' . end($main['names']), 'directions' => array_values($dirs)];
}

/**
 * 現在有沒有營運：['running'|'closed'|'unknown', 依據]
 *   有首末班：看現在是不是在「首班～末班」之間（末班過午夜也算，例如 06:00～00:30）
 *   沒有首末班：看班距表現在有沒有班（班距是估計的就標 assumed）
 * 判斷不了就是 unknown，畫面寫「暫無到站資訊」，不說停駛。
 */
function metro_service_state(int $nowS, ?string $first, ?string $last, $band, bool $assumed): array
{
    $sec = function (?string $t): ?int {
        return $t && preg_match('/^(\d{1,2}):(\d{2})/', $t, $m) ? ((int) $m[1] * 3600 + (int) $m[2] * 60) : null;
    };
    $a = $sec($first);
    $b = $sec($last);
    if ($a !== null && $b !== null) {
        if ($b <= $a) {
            $b += 86400;  // 末班過午夜
        }
        $in = ($nowS >= $a && $nowS <= $b + 120) || ($nowS + 86400 >= $a && $nowS + 86400 <= $b + 120);
        return [$in ? 'running' : 'closed', 'first_last'];
    }
    if ($band !== null) {
        return ['running', $assumed ? 'assumed' : 'timetable'];
    }
    return [$assumed ? 'closed' : 'unknown', $assumed ? 'assumed' : 'timetable'];
}

/** 擁擠度資料是「某站的某班車」：貼到停在（或正要進）那一站的列車上 */
function metro_attach_crowd(array &$dirs, array $crowd): void
{
    foreach ($crowd as $c) {
        $cands = [];
        foreach ([0, 1] as $d) {
            foreach ($dirs[$d]['stations'] as $i => $s) {
                if ($s['id'] !== $c['station']) {
                    continue;
                }
                foreach ($dirs[$d]['trains'] as $k => $t) {
                    if ($t['crowd'] === null && ($t['next'] === $i || ($t['at'] && (int) round($t['pos']) === $i))) {
                        $cands[] = [$d, $k];
                    }
                }
            }
        }
        if (count($cands) === 1 || ($cands && $c['cid'] !== '')) {
            // 兩個方向都有車：北捷的 CID 1 是往站號小的方向（例如淡水信義線往淡水）
            $pick = $cands[0];
            foreach ($cands as [$d, $k]) {
                $first = $dirs[$d]['stations'][0]['id'];
                $last = end($dirs[$d]['stations'])['id'];
                $towardSmaller = strnatcmp($last, $first) < 0;
                if (($c['cid'] === '1') === $towardSmaller) {
                    $pick = [$d, $k];
                    break;
                }
            }
            $dirs[$pick[0]]['trains'][$pick[1]]['crowd'] = $c['cars'];
        }
    }
}
