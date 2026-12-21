<?php
// 雙北公車開放資料：臺北市、新北市政府放在網路上的公車動態檔案（不用金鑰、不算 TDX 每分鐘 5 次的額度）。
//
// 每個檔案是 gzip 壓縮的 JSON，內容是「整個縣市」的資料，一次下載就有全部：
//   GetBusData.gz      每台公車的 GPS 位置        GetEstimateTime.gz 每一站還有幾秒到
//   GetBusEvent.gz     每台公車在哪一站            GetStop.gz、GetRoute.gz 站牌、路線
// 說明文件：臺北市 Data.Taipei 平台 API 說明文件（臺北市公共運輸處）。
//
// TDX 的雙北公車資料就是從這裡轉過去的，代碼一樣（TDX 前面多了 TPE、NWT）。
// 第一次下載時會拿資料庫（TDX）的站名比對；對不起來就停用，全部改回 TDX。

const OPEN_BUS_BASE = 'https://tcgbusfs.blob.core.windows.net';
const OPEN_BUS_CITIES = ['Taipei' => ['blobbus', 'TPE'], 'NewTaipei' => ['ntpcbus', 'NWT']];
const OPEN_BUS_STATIC_TTL = 6 * 3600;
const OPEN_BUS_LIVE_TTL = 25;
const OPEN_BUS_STATUS = [-1 => 1, -2 => 2, -3 => 3, -4 => 4];  // 開放資料的特殊值 → TDX 的 StopStatus

function open_bus_enabled(?string $city): bool
{
    if (!CITY_BUS_OPEN || !isset(OPEN_BUS_CITIES[$city])) {
        return false;
    }
    return (state_read('open-bus')[$city]['ok'] ?? null) !== false;
}

function open_bus_status(): array
{
    $state = state_read('open-bus');
    $out = [];
    foreach (array_keys(OPEN_BUS_CITIES) as $city) {
        $out[$city] = ['enabled' => open_bus_enabled($city)] + ($state[$city] ?? []);
    }
    return CITY_BUS_OPEN ? $out : [];
}

function open_bus_note(string $city, array $values): void
{
    $state = state_read('open-bus');
    $state[$city] = array_merge($state[$city] ?? [], $values);
    state_write('open-bus', $state);
}

/** gzip（或已經解開的）JSON → 資料列。外層通常是 {"EssentialInfo": …, "BusInfo": [...]} */
function open_bus_decode(string $raw): array
{
    if (substr($raw, 0, 2) === "\x1f\x8b") {
        $raw = gzdecode($raw);
    }
    $raw = preg_replace('/^\xEF\xBB\xBF/', '', (string) $raw);
    $data = json_decode($raw, true);
    if (is_array($data)) {
        if (array_is_list($data)) {
            return $data;
        }
        if (isset($data['BusInfo']) && is_array($data['BusInfo'])) {
            return $data['BusInfo'];
        }
        foreach ($data as $v) {
            if (is_array($v) && array_is_list($v)) {
                return $v;
            }
        }
    }
    throw new AppError('看不懂公車開放資料的格式', 502);
}

function open_bus_download(string $city, string $name, ?callable $transform = null)
{
    [$container] = OPEN_BUS_CITIES[$city];
    $resp = http_request(OPEN_BUS_BASE . "/$container/Get$name.gz", ['timeout' => 30]);
    if ($resp['status'] >= 400) {
        throw new AppError("公車開放資料回應 HTTP {$resp['status']}", 502);
    }
    $rows = open_bus_decode($resp['body']);
    return $transform ? $transform($rows) : $rows;
}

/** 動態資料（預估到站、公車位置）：同一個縣市的檔案 ttl 秒內所有使用者共用 */
function open_bus_dataset(string $city, string $name, float $ttl, ?callable $transform = null)
{
    return cache_get("open-bus:$city:$name", $ttl, fn() => open_bus_download($city, $name, $transform),
        ['error_ttl' => 120, 'max_stale' => max($ttl * 4, 120)]);
}

function ob_int($v): ?int
{
    return is_numeric($v) ? (int) $v : null;
}

/** 站牌、路線整理成查表用的格式。開放資料的站牌是「某條路線、某個方向的第幾站」 */
function open_bus_build_network(array $stopsRaw, array $routesRaw, string $prefix): array
{
    $routes = [];
    $path = [];
    foreach ($routesRaw as $r) {
        $rid = ob_int($r['Id'] ?? null);
        if ($rid === null) {
            continue;
        }
        $routes[$rid] = ['name' => trim((string) ($r['nameZh'] ?? '')), 'from' => $r['departureZh'] ?? null, 'to' => $r['destinationZh'] ?? null];
        $pa = ob_int($r['pathAttributeId'] ?? null);
        if ($pa !== null && !isset($path[$pa])) {
            $path[$pa] = $rid;  // 公車 GPS 資料的 RouteID 是附屬路線代碼，用這個對回主路線
        }
    }
    $stops = [];
    $routeStops = [];
    foreach ($stopsRaw as $s) {
        $sid = ob_int($s['Id'] ?? null);
        $rid = ob_int($s['routeId'] ?? null);
        if ($sid === null || $rid === null) {
            continue;
        }
        $go = ob_int($s['goBack'] ?? null);
        $dir = in_array($go, [0, 1], true) ? $go : 0;
        $lon = $s['showLon'] ?? $s['longitude'] ?? null;
        $lat = $s['showLat'] ?? $s['latitude'] ?? null;
        $stops[$sid] = ['route' => $rid, 'dir' => $dir, 'seq' => ob_int($s['seqNo'] ?? null) ?? 0, 'name' => trim((string) ($s['nameZh'] ?? '')),
            'lon' => is_numeric($lon) ? (float) $lon : null, 'lat' => is_numeric($lat) ? (float) $lat : null];
        $routeStops["$rid|$dir"][] = $sid;
    }
    foreach ($routeStops as &$ids) {
        usort($ids, fn($a, $b) => $stops[$a]['seq'] <=> $stops[$b]['seq']);
    }
    unset($ids);
    $byName = [];
    foreach ($routes as $rid => $r) {
        if ($r['name'] !== '') {
            $byName[$r['name']][] = $rid;
        }
    }
    return ['prefix' => $prefix, 'routes' => $routes, 'path' => $path, 'stops' => $stops, 'route_stops' => $routeStops, 'by_name' => $byName];
}

function open_bus_network(string $city): array
{
    [, $prefix] = OPEN_BUS_CITIES[$city];
    return cache_get("open-bus:$city:network", OPEN_BUS_STATIC_TTL, function () use ($city, $prefix) {
        $net = open_bus_build_network(open_bus_download($city, 'Stop'), open_bus_download($city, 'Route'), $prefix);
        open_bus_verify($city, $net);
        return $net;
    }, ['error_ttl' => 300, 'max_stale' => 2 * DAY]);
}

function ob_norm(?string $name): string
{
    return preg_replace('/[\s()（）【】\[\]．.·・-]/u', '', (string) $name);
}

/** 資料庫（TDX）的站名跟開放資料同一個代碼的站名一不一樣：[比對了幾站, 一樣的比例] */
function open_bus_match_rate(array $net, array $dbRows): array
{
    $prefix = $net['prefix'];
    $checked = $same = 0;
    foreach ($dbRows as $r) {
        $sid = (string) $r['stop_id'];
        if (!str_starts_with($sid, $prefix)) {
            continue;
        }
        $s = $net['stops'][(int) substr($sid, strlen($prefix))] ?? null;
        if (!$s) {
            continue;
        }
        $checked++;
        $same += ob_norm($s['name']) === ob_norm($r['name_zh']) ? 1 : 0;
    }
    return [$checked, $checked ? $same / $checked : 0.0];
}

function open_bus_verify(string $city, array $net): void
{
    $rows = db_ready() ? db_query('SELECT stop_id, name_zh FROM bus_stop WHERE city = ? ORDER BY stop_id LIMIT 3000', [$city]) : null;
    if (!$rows) {
        open_bus_note($city, ['ok' => null, 'note' => '資料庫還沒建好，先不比對']);
        return;
    }
    [$checked, $rate] = open_bus_match_rate($net, $rows);
    if ($checked >= 30 && $rate < 0.8) {
        open_bus_note($city, ['ok' => false, 'checked' => $checked, 'rate' => round($rate, 3), 'note' => '站牌代碼和 TDX 對不起來，改用 TDX']);
        error_log("$city 公車開放資料的站牌代碼和 TDX 不一致，改用 TDX");
    } else {
        open_bus_note($city, ['ok' => $checked >= 30 ? true : null, 'checked' => $checked, 'rate' => round($rate, 3), 'note' => null]);
    }
}

/** 預估到站整理成 [站牌代碼 => [路線代碼, 秒]]：開放資料的站牌代碼本身就分路線、分方向 */
function open_bus_compact_eta(array $rows): array
{
    $out = [];
    foreach ($rows as $r) {
        $sid = ob_int($r['StopID'] ?? null);
        if ($sid !== null) {
            $out[$sid] = [ob_int($r['RouteID'] ?? null), ob_int($r['EstimateTime'] ?? null)];
        }
    }
    return $out;
}

/** 開放資料的預估到站 → 跟 TDX 版（boards.php 的 parse_eta）一樣的格式 */
function open_bus_eta_rows(array $net, array $eta, ?array $wantStops = null, ?array $wantRoutes = null, ?string $updated = null): array
{
    $prefix = $net['prefix'];
    if ($wantStops !== null) {
        $ids = $wantStops;
    } elseif ($wantRoutes !== null) {
        $ids = [];
        foreach ($wantRoutes as $rid) {
            foreach ([0, 1] as $d) {
                foreach ($net['route_stops']["$rid|$d"] ?? [] as $sid) {
                    $ids[] = $sid;
                }
            }
        }
    } else {
        $ids = array_keys($eta);
    }
    $out = [];
    foreach ($ids as $sid) {
        if (!isset($eta[$sid]) || !isset($net['stops'][$sid])) {
            continue;
        }
        [$rid, $sec] = $eta[$sid];
        $s = $net['stops'][$sid];
        $rid = $rid ?? $s['route'];
        if ($wantRoutes !== null && !in_array($rid, $wantRoutes, true)) {
            continue;
        }
        $status = ($sec !== null && $sec >= 0) ? 0 : (OPEN_BUS_STATUS[$sec] ?? null);
        $out[] = ['route_id' => $prefix . $rid, 'route' => $net['routes'][$rid]['name'] ?? '', 'stop_id' => $prefix . $sid,
            'stop' => $s['name'], 'direction' => $s['dir'], 'seconds' => $status === 0 ? $sec : null, 'sequence' => $s['seq'],
            'status' => $status, 'next_time' => null, 'updated' => $updated, 'plate' => null, 'source' => 'open'];
    }
    return $out;
}

function open_bus_ids(array $uids, string $prefix): array
{
    $out = [];
    foreach ($uids as $u) {
        if (str_starts_with($u, $prefix) && is_numeric(substr($u, strlen($prefix)))) {
            $out[] = (int) substr($u, strlen($prefix));
        }
    }
    return $out;
}

/** 好幾個站牌的預估到站；開放資料裡找不到（或下載失敗）就回傳 null，讓呼叫的人改問 TDX */
function open_bus_stop_eta(string $city, array $stopUids): ?array
{
    if (!open_bus_enabled($city)) {
        return null;
    }
    try {
        $net = open_bus_network($city);
        if (!open_bus_enabled($city)) {
            return null;
        }
        $want = open_bus_ids($stopUids, $net['prefix']);
        if (!$want || !array_filter($want, fn($i) => isset($net['stops'][$i]))) {
            return null;
        }
        $eta = open_bus_dataset($city, 'EstimateTime', OPEN_BUS_LIVE_TTL, 'open_bus_compact_eta');
    } catch (AppError $e) {
        open_bus_note($city, ['error' => $e->getMessage()]);
        return null;
    }
    return open_bus_eta_rows($net, $eta, $want, null, iso_time(now_taipei()));
}

/** 開放資料的公車 GPS → [地圖用的點, ...] */
function open_bus_positions(array $net, array $busRaw): array
{
    $prefix = $net['prefix'];
    $latest = [];
    foreach ($busRaw as $b) {
        $plate = trim((string) ($b['BusID'] ?? ''));
        $lon = $b['Longitude'] ?? null;
        $lat = $b['Latitude'] ?? null;
        if ($plate === '' || !is_numeric($lon) || !is_numeric($lat) || !(float) $lon || !(float) $lat) {
            continue;
        }
        if ((string) ($b['BusStatus'] ?? '') === '99' || (string) ($b['DutyStatus'] ?? '') === '2') {
            continue;  // 非營運、已經收班
        }
        $sub = ob_int($b['RouteID'] ?? null);
        $rid = $net['path'][$sub] ?? (isset($net['routes'][$sub]) ? $sub : null);
        $go = ob_int($b['GoBack'] ?? null);
        $when = trim(str_replace('/', '-', (string) ($b['DataTime'] ?? '')));
        if (isset($latest[$plate]) && $latest[$plate][0] >= $when) {
            continue;
        }
        $latest[$plate] = [$when, point_feature((float) $lon, (float) $lat, [
            'plate' => $plate, 'route' => $rid !== null ? ($net['routes'][$rid]['name'] ?? '') : '',
            'route_id' => $rid !== null ? $prefix . $rid : null, 'direction' => in_array($go, [0, 1], true) ? $go : null,
            'speed' => is_numeric($b['Speed'] ?? null) ? (float) $b['Speed'] : null,
            'azimuth' => is_numeric($b['Azimuth'] ?? null) ? (float) $b['Azimuth'] : null,
            'car_type' => is_numeric($b['CarType'] ?? null) ? (int) $b['CarType'] : null,  // 0 一般、1 低地板、2 大復康巴士、3 狗狗友善
            'time' => $when, 'source' => 'open'])];
    }
    return array_values(array_map(fn($x) => $x[1], $latest));
}

/** 整個縣市的公車位置；不能用時回傳 null（改問 TDX） */
function open_bus_positions_for(string $city): ?array
{
    if (!open_bus_enabled($city)) {
        return null;
    }
    try {
        $result = cache_get("open-bus:$city:positions", 20, function () use ($city) {
            $net = open_bus_network($city);
            $buses = open_bus_positions($net, open_bus_download($city, 'BusData'));
            return collection(function_exists('bus_attach_operators') ? bus_attach_operators($buses) : $buses);
        }, ['error_ttl' => 120]);
    } catch (AppError $e) {
        open_bus_note($city, ['error' => $e->getMessage()]);
        return null;
    }
    return open_bus_enabled($city) ? $result : null;
}

/** 每台車在哪一站：[方向 => [站牌 UID => [車牌, ...]]]。已經離站的車畫在下一站前面 */
function open_bus_at_stops(array $net, array $events, int $rid): array
{
    $prefix = $net['prefix'];
    $out = [];
    foreach ($events as $e) {
        $sub = ob_int($e['RouteID'] ?? null);
        if (($net['path'][$sub] ?? $sub) !== $rid) {
            continue;
        }
        $sid = ob_int($e['StopID'] ?? null);
        $s = $net['stops'][$sid] ?? null;
        $plate = trim((string) ($e['BusID'] ?? ''));
        if (!$s || $plate === '' || $s['route'] !== $rid) {
            continue;
        }
        $order = $net['route_stops']["$rid|{$s['dir']}"] ?? [];
        $target = $sid;
        $k = array_search($sid, $order, true);
        if ((string) ($e['CarOnStop'] ?? '') === '0' && $k !== false) {
            $target = $order[$k + 1] ?? $sid;
        }
        $out[$s['dir']][$prefix . $target][] = $plate;
    }
    return $out;
}

function open_bus_pick_route(array $net, string $name, ?array $near): ?int
{
    $ids = $net['by_name'][trim($name)] ?? [];
    if (!$ids) {
        return null;
    }
    $size = fn($rid) => count($net['route_stops']["$rid|0"] ?? []) + count($net['route_stops']["$rid|1"] ?? []);
    if (count($ids) === 1 || !$near) {
        usort($ids, fn($a, $b) => $size($b) <=> $size($a));
        return $ids[0];
    }
    $gap = function ($rid) use ($net, $near) {
        $best = INF;
        foreach ([0, 1] as $d) {
            foreach ($net['route_stops']["$rid|$d"] ?? [] as $sid) {
                $p = $net['stops'][$sid];
                if ($p['lat'] && $p['lon']) {
                    $best = min($best, ($p['lat'] - $near[0]) ** 2 + ($p['lon'] - $near[1]) ** 2);
                }
            }
        }
        return $best;
    };
    usort($ids, fn($a, $b) => $gap($a) <=> $gap($b));
    return $ids[0];
}

/** 一條路線所有站的預估到站 + 每台車的位置：[路線 UID, 預估到站列, 車子位置]；找不到回傳 null */
function open_bus_route_rows(string $city, string $routeName, ?string $routeUid, ?array $near): ?array
{
    if (!open_bus_enabled($city)) {
        return null;
    }
    try {
        $net = open_bus_network($city);
        $rid = null;
        if ($routeUid && str_starts_with($routeUid, $net['prefix'])) {
            $rid = (int) substr($routeUid, strlen($net['prefix']));
            $rid = isset($net['routes'][$rid]) ? $rid : null;
        }
        $rid = $rid ?? open_bus_pick_route($net, $routeName, $near);
        if ($rid === null || !open_bus_enabled($city)) {
            return null;
        }
        $eta = open_bus_dataset($city, 'EstimateTime', OPEN_BUS_LIVE_TTL, 'open_bus_compact_eta');
        $events = open_bus_dataset($city, 'BusEvent', OPEN_BUS_LIVE_TTL);
    } catch (AppError $e) {
        open_bus_note($city, ['error' => $e->getMessage()]);
        return null;
    }
    $rows = open_bus_eta_rows($net, $eta, null, [$rid], iso_time(now_taipei()));
    $have = array_fill_keys(array_column($rows, 'stop_id'), true);
    foreach ([0, 1] as $d) {  // 預估到站沒列出的站也要顯示（沒有資料）
        foreach ($net['route_stops']["$rid|$d"] ?? [] as $sid) {
            $uid = $net['prefix'] . $sid;
            if (!isset($have[$uid])) {
                $s = $net['stops'][$sid];
                $rows[] = ['route_id' => $net['prefix'] . $rid, 'route' => $net['routes'][$rid]['name'], 'stop_id' => $uid,
                    'stop' => $s['name'], 'direction' => $d, 'seconds' => null, 'sequence' => $s['seq'], 'status' => null,
                    'next_time' => null, 'updated' => null, 'plate' => null, 'source' => 'open'];
            }
        }
    }
    return [$net['prefix'] . $rid, $rows, open_bus_at_stops($net, $events, $rid)];
}
