<?php
// 站牌、車站的附加資訊（r12）：
//   1. 每一站附近可以轉乘的大眾運輸（捷運各線、臺鐵、高鐵、機場、碼頭、YouBike），像台北市公車動態網的站牌圖示
//   2. 公車車輛資訊：時速、車種（低地板、大復康巴士…）、電動車
// 轉乘資訊只查資料庫（不花 TDX）；車種一週向 TDX 查一次（雙北用市政府開放資料，不花 TDX）。

require_once __DIR__ . '/places.php';

const TRANSFER_RADIUS_M = 300;     // 走 4 分鐘內的軌道車站、機場、碼頭算「可以轉乘」
const TRANSFER_BIKE_M = 150;       // YouBike 站要更近才列
const TRANSFER_KINDS = ['metro', 'lightrail', 'tra', 'thsr', 'air', 'ferry', 'bike'];
const BUS_CAR_TYPES = [0 => '一般', 1 => '低地板', 2 => '大復康巴士', 3 => '狗狗友善'];

/** 捷運站碼 → 線：TRTC 的 R10 → R（淡水信義線，紅色） */
function metro_line_index(): array
{
    static $idx = null;
    if ($idx !== null) {
        return $idx;
    }
    $idx = [];
    foreach (db_query('SELECT operator_id, code, name_zh, color FROM metro_line', [], true) ?? [] as $r) {
        $idx[$r['operator_id']][$r['code']] = ['code' => $r['code'], 'name' => $r['name_zh'],
            'color' => $r['color'] ?: (function_exists('line_color') ? line_color($r['operator_id'], $r['code']) : null)];
    }
    return $idx;
}

/** metro:TRTC:R10 → ['operator' => 'TRTC', 'line' => R 的資料]；找不到線回傳 null */
function metro_line_of_station(string $id): ?array
{
    if (!preg_match('/^(?:metro|lightrail):([^:]+):([A-Za-z]+)\d/', $id, $m)) {
        return null;
    }
    $lines = metro_line_index()[$m[1]] ?? [];
    $code = strtoupper($m[2]);
    // 站碼字母可能比線的代碼長（例如 BR 線的站 BR01、環狀線 Y07），先找完全一樣的，再找開頭一樣的
    $line = $lines[$code] ?? null;
    if (!$line) {
        foreach ($lines as $c => $l) {
            if (str_starts_with($code, strtoupper($c))) {
                $line = $l;
                break;
            }
        }
    }
    return $line ? ['operator' => $m[1], 'line' => $line] : null;
}

/**
 * 一個點附近可以轉乘的：[{kind, name, distance, lines?: [{code, name, color}], count?}]
 * $skip：不要列的（例如目前這條捷運線本身：['TRTC:BL']）
 */
function stop_transfers(float $lat, float $lon, array $skip = []): array
{
    $rows = nearby_rows($lat, $lon, TRANSFER_RADIUS_M, TRANSFER_KINDS, 120);
    $out = [];
    $bikes = ['n' => 0, 'd' => null];
    foreach ($rows as $r) {
        $kind = $r['kind'];
        $d = (int) round($r['distance']);
        if ($kind === 'bike') {
            if ($d <= TRANSFER_BIKE_M) {
                $bikes['n']++;
                $bikes['d'] = $bikes['d'] === null ? $d : min($bikes['d'], $d);
            }
            continue;
        }
        if ($kind === 'metro' || $kind === 'lightrail') {
            $ml = metro_line_of_station((string) $r['id']);
            if (!$ml) {
                continue;
            }
            $key = $ml['operator'] . ':' . $ml['line']['code'];
            if (in_array($key, $skip, true)) {
                continue;
            }
            $gk = "$kind|{$r['operator']}|{$r['name']}";
            if (!isset($out[$gk])) {
                $out[$gk] = ['kind' => $kind, 'name' => station_name_parts((string) $r['name'])['name'], 'distance' => $d, 'lines' => []];
            }
            if (!in_array($ml['line']['code'], array_column($out[$gk]['lines'], 'code'), true)) {
                $out[$gk]['lines'][] = $ml['line'];
            }
            $out[$gk]['distance'] = min($out[$gk]['distance'], $d);
            continue;
        }
        $gk = "$kind|{$r['name']}";
        if (!isset($out[$gk]) && !in_array($kind, $skip, true)) {
            $out[$gk] = ['kind' => $kind, 'name' => $r['name'], 'distance' => $d];
        }
    }
    $order = ['thsr' => 0, 'tra' => 1, 'air' => 2, 'metro' => 3, 'lightrail' => 4, 'ferry' => 5];
    $list = array_values($out);
    usort($list, fn($a, $b) => [$order[$a['kind']] ?? 9, $a['distance']] <=> [$order[$b['kind']] ?? 9, $b['distance']]);
    if ($bikes['n']) {
        $list[] = ['kind' => 'bike', 'name' => 'YouBike', 'count' => $bikes['n'], 'distance' => $bikes['d']];
    }
    return $list;
}

/**
 * 一整串站（路線圖、捷運線）各自的轉乘資訊，一天算一次。
 * $stops：[['id' =>, 'lat' =>, 'lon' =>], ...]；回傳 [站 id => [...]]（沒有轉乘的站不放）
 */
function stops_transfers(array $stops, array $skip = []): array
{
    if (!$stops || !db_ready()) {
        return [];
    }
    $key = 'stop-transfers:v1:' . md5(json_encode([array_map(fn($s) => [$s['id'], round((float) $s['lat'], 5), round((float) $s['lon'], 5)], $stops), $skip]));
    try {
        return cache_get($key, DAY, function () use ($stops, $skip) {
            $out = [];
            foreach ($stops as $s) {
                if (!isset($s['lat'], $s['lon']) || $s['lat'] === null) {
                    continue;
                }
                $t = stop_transfers((float) $s['lat'], (float) $s['lon'], $skip);
                if ($t) {
                    $out[(string) $s['id']] = $t;
                }
            }
            return $out;
        }, ['error_ttl' => 300]);
    } catch (Throwable $e) {
        return [];
    }
}

function bus_flag($v): ?bool
{
    if ($v === null || $v === '') {
        return null;
    }
    if (is_bool($v)) {
        return $v;
    }
    return in_array(strtolower((string) $v), ['1', 'true', 'y', 'yes'], true);
}

/** 車種：TDX v2/Bus/Vehicle（一週一次）→ [車牌 => ['type' => '低地板', 'electric' => bool|null]] */
function bus_vehicle_types(string $city): array
{
    try {
        return cache_get("bus-vehicle:v1:$city", WEEK, function () use ($city) {
            $raw = tdx_optional($city === INTERCITY ? 'v2/Bus/Vehicle/InterCity' : "v2/Bus/Vehicle/City/$city", WEEK);
            $out = [];
            foreach ($raw as $v) {
                $plate = trim((string) ($v['PlateNumb'] ?? ''));
                if ($plate === '') {
                    continue;
                }
                $t = to_int($v['VehicleType'] ?? null);
                $out[$plate] = ['type' => $t === null ? null : (BUS_CAR_TYPES[$t] ?? null), 'electric' => bus_flag($v['IsElectric'] ?? null)];
            }
            return $out;
        }, ['error_ttl' => 3600]);
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * 這條路線上的車：[車牌 => ['speed' => km/h, 'type' => '低地板', 'electric' => bool|null, 'time' => GPS 時間]]
 * 雙北：市政府開放資料的 GPS（20 秒更新，有 CarType）。其他縣市：地圖的公車圖層已經抓過就用那份；
 * 沒有的話只查這一條路線的 GPS（$need：這條路線現在真的有車才查，不浪費 TDX）。
 */
function bus_live_vehicles(string $city, string $routeName, bool $need): array
{
    if (!$need) {
        return [];
    }
    require_once __DIR__ . '/transit.php';
    $out = [];
    $put = function (array $p) use (&$out) {
        $plate = trim((string) ($p['plate'] ?? ''));
        if ($plate === '') {
            return;
        }
        $ct = isset($p['car_type']) && is_numeric($p['car_type']) ? (int) $p['car_type'] : null;
        $out[$plate] = ['speed' => is_numeric($p['speed'] ?? null) ? (int) round((float) $p['speed']) : null,
            'type' => $ct === null ? null : (BUS_CAR_TYPES[$ct] ?? null), 'electric' => null, 'time' => $p['time'] ?? null];
    };
    $open = open_bus_positions_for($city);
    if ($open !== null) {
        foreach ($open['features'] ?? [] as $f) {
            $put($f['properties']);
        }
        return $out;
    }
    $cached = cache_peek("bus:$city", 180);
    if (is_array($cached) && isset($cached['features'])) {
        foreach ($cached['features'] as $f) {
            if (($f['properties']['route'] ?? '') === $routeName) {
                $put($f['properties']);
            }
        }
    } else {
        foreach (tdx_optional_live(bus_path('RealTimeByFrequency', $city, $routeName)) as $b) {
            $put(['plate' => $b['PlateNumb'] ?? null, 'speed' => $b['Speed'] ?? null, 'time' => $b['GPSTime'] ?? null]);
        }
    }
    $types = bus_vehicle_types($city);
    foreach ($out as $plate => &$v) {
        if (isset($types[$plate])) {
            $v['type'] = $v['type'] ?? $types[$plate]['type'];
            $v['electric'] = $types[$plate]['electric'];
        }
    }
    unset($v);
    return $out;
}

/** 車牌 → 前端用的車輛資訊（只放有值的欄位） */
function bus_vehicle_fields(?array $v): array
{
    if (!$v) {
        return [];
    }
    return array_filter(['speed' => $v['speed'] ?? null, 'car_type' => $v['type'] ?? null, 'electric' => $v['electric'] ?? null],
        fn($x) => $x !== null);
}
