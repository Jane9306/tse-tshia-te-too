<?php
// 公車即時位置、YouBike 站點即時車數、點一台公車時畫出它的路線。

require_once __DIR__ . '/open_bus.php';

const BIKE_SERVICE_STATUS = [0 => '停止營運', 1 => '正常營運', 2 => '暫停營運'];

/** 公車 GPS 位置。雙北用市政府的開放資料（約 20 秒更新、不花 TDX 額度）；其他縣市、或開放資料不能用時問 TDX */
function bus_positions(string $city): array
{
    $opened = open_bus_positions_for($city);
    if ($opened !== null) {
        return $opened;
    }
    // 免費方案每分鐘只能呼叫 5 次，公車改成 1 分鐘更新一次
    return cache_get("bus:$city", tdx_ttl(20, 60), function () use ($city) {
        $latest = [];
        $path = $city === INTERCITY ? 'v2/Bus/RealTimeByFrequency/InterCity' : "v2/Bus/RealTimeByFrequency/City/$city";
        foreach (unwrap(tdx_get($path)) as $b) {
            $pos = $b['BusPosition'] ?? [];
            $lon = $pos['PositionLon'] ?? null;
            $lat = $pos['PositionLat'] ?? null;
            $plate = $b['PlateNumb'] ?? null;
            if (!$lon || !$lat || !$plate) {
                continue;
            }
            $t = (string) ($b['GPSTime'] ?? '');
            if (isset($latest[$plate]) && $latest[$plate][0] >= $t) {
                continue;  // 同一台車只留最新的一筆
            }
            $latest[$plate] = [$t, point_feature((float) $lon, (float) $lat, [
                'plate' => $plate, 'route' => zh($b['RouteName'] ?? null), 'route_id' => $b['RouteUID'] ?? null,
                'direction' => $b['Direction'] ?? null, 'speed' => $b['Speed'] ?? null, 'azimuth' => $b['Azimuth'] ?? null,
                'time' => $t, 'source' => 'tdx', 'city' => $city, 'operator_id' => (string) ($b['OperatorID'] ?? '') ?: null])];
        }
        return collection(bus_attach_operators(array_map(fn($x) => $x[1], $latest)));
    }, ['error_ttl' => 30, 'max_stale' => 180]);
}

/**
 * 每台公車加上業者名稱：先看這台車自己回報的業者代碼，對不到再用路線的業者（資料庫裡建好的）。
 * 一次查一批，免得幾千台車查幾千次。
 */
function bus_attach_operators(array $features): array
{
    if (!$features || !db_ready()) {
        return $features;
    }
    $routeIds = array_values(array_unique(array_filter(array_map(fn($f) => $f['properties']['route_id'] ?? null, $features))));
    $opIds = array_values(array_unique(array_filter(array_map(fn($f) => $f['properties']['operator_id'] ?? null, $features))));
    $byRoute = $byOp = [];
    foreach (array_chunk($routeIds, 400) as $chunk) {
        $marks = implode(',', array_fill(0, count($chunk), '?'));
        foreach (db_query("SELECT r.route_id, o.name_zh FROM bus_route r JOIN operator o ON o.operator_id = r.operator_id WHERE r.route_id IN ($marks)", $chunk, true) ?? [] as $r) {
            $byRoute[$r['route_id']] = $r['name_zh'];
        }
    }
    foreach (array_chunk($opIds, 400) as $chunk) {
        $marks = implode(',', array_fill(0, count($chunk), '?'));
        foreach (db_query("SELECT operator_id, name_zh FROM operator WHERE operator_id IN ($marks)", $chunk, true) ?? [] as $r) {
            $byOp[$r['operator_id']] = $r['name_zh'];
        }
    }
    foreach ($features as &$f) {
        $pr = &$f['properties'];
        $name = $byOp[$pr['operator_id'] ?? ''] ?? null;
        $pr['operator'] = ($name && $name !== '公車業者') ? $name : ($byRoute[$pr['route_id'] ?? ''] ?? null);
        unset($pr);
    }
    unset($f);
    return $features;
}

/** YouBike 原始資料：[站點清單, [StationUID => 即時車數]]。地圖、看板、路線規劃共用 */
function bike_snapshot(string $city): array
{
    $stations = unwrap(tdx_cached("v2/Bike/Station/City/$city", WEEK));
    $availability = unwrap(tdx_cached("v2/Bike/Availability/City/$city", tdx_ttl(60, 120), ['error_ttl' => 30, 'max_stale' => 600]));
    $byUid = [];
    foreach ($availability as $a) {
        $byUid[$a['StationUID'] ?? ''] = $a;
    }
    return [$stations, $byUid];
}

function bike_name(array $station): string
{
    return preg_replace('/^YouBike[12]\.0_/', '', zh($station['StationName'] ?? null));
}

/** YouBike 站點 + 即時可借、可還數量（GeoJSON） */
function bike_stations(string $city): array
{
    return cache_get("bike:$city", 30, function () use ($city) {
        [$stations, $availability] = bike_snapshot($city);
        $features = [];
        foreach ($stations as $s) {
            $pos = $s['StationPosition'] ?? [];
            if (empty($pos['PositionLon']) || empty($pos['PositionLat'])) {
                continue;
            }
            $a = $availability[$s['StationUID'] ?? ''] ?? [];
            $features[] = point_feature((float) $pos['PositionLon'], (float) $pos['PositionLat'], [
                'id' => $s['StationUID'] ?? null, 'name' => bike_name($s), 'rent' => $a['AvailableRentBikes'] ?? null,
                'return' => $a['AvailableReturnBikes'] ?? null, 'ebikes' => $a['AvailableRentBikesDetail']['ElectricBikes'] ?? null,
                'capacity' => $s['BikesCapacity'] ?? null, 'status' => BIKE_SERVICE_STATUS[$a['ServiceStatus'] ?? -1] ?? null]);
        }
        return collection($features);
    }, ['error_ttl' => 30]);
}

// ---------- 點公車：這條路線會經過哪些站 ----------

/** TDX StopOfRoute → 這個方向的站牌（依站序）。同一條路線有好幾個支線時，取站數最多的那個 */
/** 只有路線名稱時：找出 RouteUID（名稱完全一樣 > 第一筆） */
function bus_route_uid_by_name($raw, string $routeName, bool $exact = false): string
{
    $want = normalize($routeName);
    $first = '';
    foreach (unwrap($raw) as $r) {
        $uid = (string) ($r['RouteUID'] ?? '');
        if ($uid === '') {
            continue;
        }
        $first = $first ?: $uid;
        if (normalize(zh($r['RouteName'] ?? null)) === $want) {
            return $uid;
        }
    }
    return $exact ? '' : $first;  // exact：名稱要完全一樣，不然當作這個縣市沒有
}

function pick_route_stops($raw, string $routeId, int $direction): array
{
    $best = [];
    foreach (unwrap($raw) as $r) {
        if (($r['RouteUID'] ?? null) !== $routeId || (int) ($r['Direction'] ?? 0) !== $direction) {
            continue;
        }
        $list = $r['Stops'] ?? [];
        usort($list, fn($a, $b) => (int) ($a['StopSequence'] ?? 0) <=> (int) ($b['StopSequence'] ?? 0));
        $stops = [];
        foreach ($list as $st) {
            $pos = $st['StopPosition'] ?? [];
            if (!empty($pos['PositionLon']) && !empty($pos['PositionLat'])) {
                $stops[] = ['id' => $st['StopUID'] ?? null, 'name' => zh($st['StopName'] ?? null), 'lon' => (float) $pos['PositionLon'],
                    'lat' => (float) $pos['PositionLat'], 'sequence' => (int) ($st['StopSequence'] ?? 0)];
            }
        }
        if (count($stops) > count($best)) {
            $best = $stops;
        }
    }
    return $best;
}

/**
 * r12：同一條路線、同一個方向的「別的走法」（附屬路線：區間車終點不同、繞駛經過別的站）。
 * 只回傳「有主線沒有的站」的走法（只是主線一段的區間車不另外列，到站時間本來就合在主線裡）；最多 2 個。
 * 回傳 [['stops' => [...], 'label' => '往 新莊（區間）' 或 '往 板橋（經 XX）'], ...]
 */
function pick_route_variants($raw, string $routeId, int $direction, array $main): array
{
    $mainIds = array_flip(array_column($main, 'id'));
    $mainNames = array_flip(array_column($main, 'name'));
    $mainEnd = end($main)['name'] ?? '';
    $out = [];
    $seen = [];
    foreach (unwrap($raw) as $r) {
        if (($r['RouteUID'] ?? null) !== $routeId || (int) ($r['Direction'] ?? 0) !== $direction) {
            continue;
        }
        $list = $r['Stops'] ?? [];
        usort($list, fn($a, $b) => (int) ($a['StopSequence'] ?? 0) <=> (int) ($b['StopSequence'] ?? 0));
        $stops = [];
        foreach ($list as $st) {
            $pos = $st['StopPosition'] ?? [];
            if (!empty($pos['PositionLon']) && !empty($pos['PositionLat'])) {
                $stops[] = ['id' => $st['StopUID'] ?? null, 'name' => zh($st['StopName'] ?? null), 'lon' => (float) $pos['PositionLon'],
                    'lat' => (float) $pos['PositionLat'], 'sequence' => (int) ($st['StopSequence'] ?? 0)];
            }
        }
        $extra = array_values(array_filter($stops, fn($x) => !isset($mainIds[$x['id']]) && !isset($mainNames[$x['name']])));
        $key = implode('|', array_column($stops, 'id'));
        if (count($stops) < 2 || !$extra || isset($seen[$key])) {
            continue;  // 主線的一段（區間車）或一模一樣：不另外列
        }
        $seen[$key] = true;
        $end = end($stops)['name'];
        $sub = zh($r['SubRouteName'] ?? null);
        $label = '往 ' . $end . ($end !== $mainEnd ? '（區間）' : '（經 ' . $extra[0]['name'] . '）');
        $out[] = ['stops' => $stops, 'label' => $label, 'subroute' => $sub ?: null];
        if (count($out) >= 2) {
            break;
        }
    }
    return $out;
}

/** TDX 公車路線線型（WKT）→ 這個方向最長的一段 */
function pick_route_shape($raw, string $routeId, int $direction): ?array
{
    $cands = array_values(array_filter(unwrap($raw), fn($r) => ($r['RouteUID'] ?? null) === $routeId));
    $same = array_values(array_filter($cands, fn($r) => isset($r['Direction']) && (int) $r['Direction'] === $direction));
    $lines = [];
    foreach ($same ?: $cands as $r) {
        foreach (parse_wkt_lines($r['Geometry'] ?? null) as $line) {
            $lines[] = $line;
        }
    }
    if (!$lines) {
        return null;
    }
    usort($lines, fn($a, $b) => count($b) <=> count($a));
    return array_map(fn($p) => [round($p[0], 6), round($p[1], 6)], $lines[0]);
}

/** TDX 預估到站 → 這台車（車牌）到每一站還要幾秒：[StopUID => 秒] */
function plate_etas($raw, string $routeId, int $direction, string $plate): array
{
    $out = [];
    foreach (unwrap($raw) as $r) {
        if (($r['RouteUID'] ?? null) !== $routeId || (int) ($r['Direction'] ?? 0) !== $direction) {
            continue;
        }
        $cands = [[$r['PlateNumb'] ?? null, $r['EstimateTime'] ?? null]];
        foreach ($r['Estimates'] ?? [] as $e) {
            if (is_array($e)) {
                $cands[] = [$e['PlateNumb'] ?? null, $e['EstimateTime'] ?? null];
            }
        }
        foreach ($cands as [$p, $sec]) {
            if ($p && $p === $plate && is_numeric($sec)) {
                $out[$r['StopUID'] ?? ''] = (int) $sec;
                break;
            }
        }
    }
    return $out;
}

/** 路線線型 + 沿途站牌（站牌先查資料庫，沒有才問 TDX）；有車牌的話加上這台車到每一站的預估時間 */
function bus_route(string $city, string $routeId, string $routeName, int $direction, ?string $plate = null): array
{
    $stops = [];
    $source = 'db';
    $rows = db_ready() ? db_query('SELECT s.stop_id, s.name_zh, s.lat, s.lng, rs.sequence FROM bus_route_stop rs
        JOIN bus_stop s ON s.stop_id = rs.stop_id WHERE rs.route_id = ? AND rs.direction = ? ORDER BY rs.sequence', [$routeId, $direction]) : null;
    foreach ($rows ?? [] as $r) {
        $stops[] = ['id' => $r['stop_id'], 'name' => $r['name_zh'], 'lon' => round((float) $r['lng'], 6),
            'lat' => round((float) $r['lat'], 6), 'sequence' => (int) $r['sequence']];
    }
    $name = rawurlencode($routeName);
    $area = $city === INTERCITY ? 'InterCity' : "City/$city";  // 公路客運沒有縣市
    if (!$stops) {
        $source = 'tdx';
        $stops = pick_route_stops(tdx_cached("v2/Bus/StopOfRoute/$area/$name", WEEK), $routeId, $direction);
    }
    $shape = null;
    try {  // 線型抓不到就算了，前端會把站牌連起來
        $shape = pick_route_shape(tdx_cached("v2/Bus/Shape/$area/$name", MONTH, ['error_ttl' => 1800]), $routeId, $direction);
    } catch (AppError $e) {
    }
    if ($plate && $stops) {
        try {
            $etas = plate_etas(tdx_cached("v2/Bus/EstimatedTimeOfArrival/$area/$name", tdx_ttl(30, 60), ['error_ttl' => 30]),
                $routeId, $direction, $plate);
        } catch (AppError $e) {
            $etas = [];
        }
        foreach ($stops as &$s) {
            $s['eta'] = $etas[$s['id']] ?? null;
        }
        unset($s);
    }
    return ['route_id' => $routeId, 'route' => $routeName, 'direction' => $direction, 'stops' => $stops, 'shape' => $shape, 'source' => $source];
}
