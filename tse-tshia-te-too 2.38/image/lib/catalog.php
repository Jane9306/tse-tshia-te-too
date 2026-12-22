<?php
// 車站資料庫：把 TDX 的靜態資料整理成資料表的列（純計算，方便測試）。寫入資料庫的流程在 tools/seed.php。
//
// 轉乘站區（transfer_hub）是自己算出來的：
//   1. 臺鐵、高鐵、捷運車站彼此距離在 250 公尺內的，連成同一個站區（像台北車站：臺鐵、高鐵、BL12、R10）
//   2. 公車站牌、YouBike 站離站區中心 300 公尺內，就歸到最近的站區
//   3. walk_time = 走到站區中心的秒數（每秒 1.2 公尺；軌道車站再加 60 秒進出站）

const HUB_RADIUS = 250;
const HUB_MEMBER_RADIUS = 300;
const WALK_SPEED = 1.2;
const RAIL_OVERHEAD = 60;

const TRA_CLASS = ['0' => '特等站', '1' => '一等站', '2' => '二等站', '3' => '三等站', '4' => '簡易站', '5' => '招呼站',
    '6' => '號誌站', 'A' => '貨運站', 'B' => '基地站', 'X' => '非營業站'];

/** 從 TDX 物件取出 [經度, 緯度]；不在台灣附近回傳 null */
function lonlat(array $obj, string $key = 'StationPosition'): ?array
{
    $pos = $obj[$key] ?? [];
    $lon = $pos['PositionLon'] ?? null;
    $lat = $pos['PositionLat'] ?? null;
    if (!is_numeric($lon) || !is_numeric($lat)) {
        return null;
    }
    $lon = (float) $lon;
    $lat = (float) $lat;
    return ($lon >= 117.5 && $lon <= 123.5 && $lat >= 20.5 && $lat <= 27.0) ? [$lon, $lat] : null;
}

function station_row($sid, $name, ?array $ll, array $extra = []): ?array
{
    $zh = zh($name);
    if (!$sid || !$ll || $zh === '') {
        return null;
    }
    return ['station_id' => (string) $sid, 'name_zh' => $zh, 'name_en' => en($name), 'search' => normalize($zh),
        'lng' => $ll[0], 'lat' => $ll[1]] + $extra;
}

function parse_tra_stations($raw): array
{
    $out = [];
    foreach (unwrap($raw, 'Stations') as $s) {
        $city = $s['LocationCity'] ?? null;
        $r = station_row($s['StationID'] ?? null, $s['StationName'] ?? null, lonlat($s), [
            'city' => is_array($city) ? zh($city) : ($city ?: null),
            'station_class' => TRA_CLASS[(string) ($s['StationClass'] ?? '')] ?? null,
        ]);
        if ($r) {
            $out[] = $r;
        }
    }
    return $out;
}

function parse_thsr_stations($raw): array
{
    return array_values(array_filter(array_map(
        fn($s) => station_row($s['StationID'] ?? null, $s['StationName'] ?? null, lonlat($s)), unwrap($raw))));
}

function parse_metro_stations(string $op, $raw): array
{
    $out = [];
    foreach (unwrap($raw) as $s) {
        $code = trim((string) ($s['StationID'] ?? ''));
        $r = station_row($code ? "$op-$code" : null, $s['StationName'] ?? null, lonlat($s),
            ['operator_id' => $op, 'code' => $code, 'light_rail' => in_array($op, LIGHT_RAIL, true) ? 1 : 0]);
        if ($r) {
            $out[] = $r;
        }
    }
    return $out;
}

function line_code(array $item): string
{
    return trim((string) ($item['LineID'] ?? $item['LineNo'] ?? ''));
}

/** 路線：TDX 的 Line（名稱、顏色）沒有的話，用 StationOfLine 的代碼補 */
function parse_metro_lines(string $op, $linesRaw, $stationOfLineRaw): array
{
    $lines = [];
    foreach (unwrap($linesRaw) as $l) {
        $code = line_code($l);
        if ($code !== '') {
            $lines[$code] = ['line_id' => "$op-$code", 'operator_id' => $op, 'code' => $code,
                'name_zh' => zh($l['LineName'] ?? null) ?: $code, 'name_en' => en($l['LineName'] ?? null),
                'color' => line_color($op, $code, $l)];
        }
    }
    foreach (unwrap($stationOfLineRaw) as $item) {
        $code = line_code($item);
        if ($code !== '' && !isset($lines[$code])) {
            $lines[$code] = ['line_id' => "$op-$code", 'operator_id' => $op, 'code' => $code,
                'name_zh' => LINE_NAMES["$op:$code"] ?? $code, 'name_en' => null, 'color' => line_color($op, $code)];
        }
    }
    return array_values($lines);
}

/** 每條路線的站序，加上開到下一站的秒數 */
function parse_line_stations(string $op, $stationOfLineRaw, $s2sRaw, array $known): array
{
    $run = [];
    foreach (unwrap($s2sRaw) as $rec) {
        foreach ($rec['TravelTimes'] ?? [] as $hop) {
            $key = ($hop['FromStationID'] ?? '') . '>' . ($hop['ToStationID'] ?? '');
            $sec = to_int($hop['RunTime'] ?? null);
            if ($sec && !isset($run[$key])) {
                $run[$key] = $sec;
            }
        }
    }
    $out = [];
    foreach (unwrap($stationOfLineRaw) as $item) {
        $code = line_code($item);
        $stops = $item['Stations'] ?? [];
        usort($stops, fn($a, $b) => to_int($a['Sequence'] ?? 0, 0) <=> to_int($b['Sequence'] ?? 0, 0));
        foreach ($stops as $i => $s) {
            $sid = (string) ($s['StationID'] ?? '');
            if (!isset($known["$op-$sid"])) {
                continue;
            }
            $next = isset($stops[$i + 1]) ? (string) ($stops[$i + 1]['StationID'] ?? '') : null;
            $out[] = ['line_id' => "$op-$code", 'sequence' => to_int($s['Sequence'] ?? null, $i + 1),
                'station_id' => "$op-$sid", 'run_time' => $next !== null ? ($run["$sid>$next"] ?? null) : null];
        }
    }
    return $out;
}

/** TDX ServiceDay → 「平日」「假日」「週六」… */
function service_day_label(array $service): string
{
    $tag = trim((string) ($service['ServiceTag'] ?? ''));
    if ($tag !== '') {
        return $tag;
    }
    $days = [];
    foreach (WEEKDAYS as $i => $name) {
        if (to_int($service[$name] ?? null) === 1 || ($service[$name] ?? null) === true) {
            $days[] = $i;
        }
    }
    if ($days === [0, 1, 2, 3, 4]) {
        return '平日';
    }
    if ($days === [5, 6]) {
        return '假日';
    }
    $names = ['一', '二', '三', '四', '五', '六', '日'];
    return $days ? '週' . implode('', array_map(fn($d) => $names[$d], $days)) : '每日';
}

/**
 * TDX ServiceDay → 哪幾天有開（ISO：1＝週一…7＝週日）。
 * 先看 Monday…Sunday 旗標；沒有旗標才用 ServiceTag 的文字判斷（「平日」「假日」「週六」「星期日」「例假日」…）。
 * 看不出來回傳 []（前端就不預選，讓使用者自己選，不會猜成星期日）。
 */
function service_day_set(array $service): array
{
    $days = [];
    foreach (WEEKDAYS as $i => $name) {
        if (to_int($service[$name] ?? null) === 1 || ($service[$name] ?? null) === true) {
            $days[] = $i + 1;
        }
    }
    if ($days) {
        return $days;
    }
    return service_day_set_from_label(trim((string) ($service['ServiceTag'] ?? '')));
}

function service_day_set_from_label(string $label): array
{
    if ($label === '' || $label === '每日' || str_contains($label, '全週') || str_contains($label, '每天')) {
        return $label === '' ? [] : [1, 2, 3, 4, 5, 6, 7];
    }
    if (str_contains($label, '平日') || str_contains($label, '週間')) {
        return [1, 2, 3, 4, 5];
    }
    if (str_contains($label, '假日') || str_contains($label, '週末')) {
        return [6, 7];
    }
    $names = ['一' => 1, '二' => 2, '三' => 3, '四' => 4, '五' => 5, '六' => 6, '日' => 7, '天' => 7];
    // 「週一至週五」：先拿掉中間重複的「週」，變成「週一至五」
    $label = preg_replace('/(至|到|~|～|、)(?:週|周|星期|禮拜)/u', '$1', $label);
    if (preg_match('/(?:週|周|星期|禮拜)([一二三四五六日天至到~～、]+)/u', $label, $m)) {
        $chars = preg_split('//u', $m[1], -1, PREG_SPLIT_NO_EMPTY);
        $out = [];
        for ($i = 0; $i < count($chars); $i++) {
            $c = $chars[$i];
            if (isset($names[$c])) {
                $out[] = $names[$c];
            } elseif (in_array($c, ['至', '到', '~', '～'], true) && $out && isset($chars[$i + 1], $names[$chars[$i + 1]])) {
                for ($d = end($out) + 1; $d < $names[$chars[$i + 1]]; $d++) {
                    $out[] = $d;
                }
            }
        }
        $out = array_values(array_unique($out));
        sort($out);
        return $out;
    }
    return [];
}

function runs_on_label(string $label, int $weekday): bool
{
    if ($label === '平日') {
        return $weekday < 5;
    }
    if ($label === '假日') {
        return $weekday >= 5;
    }
    if (str_starts_with($label, '週')) {
        $names = ['一', '二', '三', '四', '五', '六', '日'];
        return str_contains($label, $names[$weekday]);
    }
    return true;
}

function flag($v): int
{
    if (is_bool($v)) {
        return (int) $v;
    }
    if (is_numeric($v)) {
        return (int) ((int) $v !== 0);
    }
    return in_array(strtolower(trim((string) $v)), ['true', 'y', 'yes'], true) ? 1 : 0;
}

function parse_exits(string $op, $raw, array $known): array
{
    $out = [];
    foreach (unwrap($raw) as $e) {
        $sid = "$op-" . ($e['StationID'] ?? '');
        $exitId = trim((string) (($e['ExitID'] ?? '') ?: zh($e['ExitName'] ?? null)));
        if (!isset($known[$sid]) || $exitId === '' || isset($out["$sid|$exitId"])) {
            continue;
        }
        $pos = lonlat($e, 'ExitPosition');
        $out["$sid|$exitId"] = ['station_id' => $sid, 'exit_id' => $exitId,
            'name_zh' => zh($e['ExitName'] ?? null) ?: $exitId,
            'description' => trim((string) ($e['LocationDescription'] ?? '')) ?: null,
            'elevator' => flag($e['Elevator'] ?? null), 'escalator' => flag($e['Escalator'] ?? null),
            'stair' => flag($e['Stair'] ?? null), 'lng' => $pos[0] ?? null, 'lat' => $pos[1] ?? null];
    }
    return array_values($out);
}

function hhmm($text): ?string
{
    $s = clock_seconds($text);
    return $s === null ? null : sprintf('%02d:%02d', intdiv($s, 3600) % 24, intdiv($s, 60) % 60);
}

function parse_first_last(string $op, $raw, array $known): array
{
    $out = [];
    foreach (unwrap($raw) as $r) {
        $sid = "$op-" . ($r['StationID'] ?? '');
        $first = hhmm($r['FirstTrainTime'] ?? null);
        $last = hhmm($r['LastTrainTime'] ?? null);
        $destId = $r['DestinationStationID'] ?? $r['DestinationStaionID'] ?? '';  // TDX 拼錯過，兩種都試
        $dest = zh($r['DestinationStationName'] ?? null) ?: zh($r['TripHeadSign'] ?? null) ?: (string) $destId;
        if (!isset($known[$sid]) || !$first || !$last || $dest === '') {
            continue;
        }
        $line = "$op-" . line_code($r);
        $day = service_day_label($r['ServiceDay'] ?? []);
        $out["$sid|$line|$dest|$day"] = ['station_id' => $sid, 'line_id' => $line, 'destination' => $dest,
            'service_day' => $day, 'first_time' => $first, 'last_time' => $last];
    }
    return array_values($out);
}

function parse_bike_stations(string $city, $raw): array
{
    $out = [];
    foreach (unwrap($raw) as $s) {
        $name = $s['StationName'] ?? [];
        if (is_array($name)) {
            $name = array_map(fn($v) => preg_replace('/^YouBike[12]\.0_/', '', (string) $v), $name);
        }
        $r = station_row($s['StationUID'] ?? null, $name, lonlat($s),
            ['city' => $city, 'capacity' => to_int($s['BikesCapacity'] ?? null)]);
        if ($r) {
            $out[] = $r;
        }
    }
    return $out;
}

/** 回傳 [營運單位們, 路線們]。一條路線有好幾家業者時取第一家 */
function parse_bus_routes(string $city, $raw): array
{
    $operators = [];
    $routes = [];
    foreach (unwrap($raw) as $r) {
        $uid = $r['RouteUID'] ?? null;
        $name = zh($r['RouteName'] ?? null);
        if (!$uid || $name === '') {
            continue;
        }
        $op = ($r['Operators'] ?? [])[0] ?? [];
        $opId = (string) (($op['OperatorID'] ?? '') ?: ($op['OperatorCode'] ?? '') ?: "$city-unknown");
        $operators[$opId] = ['operator_id' => $opId, 'name_zh' => zh($op['OperatorName'] ?? null) ?: '公車業者',
            'name_en' => en($op['OperatorName'] ?? null)];
        $routes[] = ['route_id' => $uid, 'city' => $city, 'name_zh' => $name, 'name_en' => en($r['RouteName'] ?? null),
            'search' => normalize($name), 'fare' => trim((string) ($r['TicketPriceDescriptionZh'] ?? '')) ?: null,
            'departure' => trim((string) ($r['DepartureStopNameZh'] ?? '')) ?: null,
            'destination' => trim((string) ($r['DestinationStopNameZh'] ?? '')) ?: null, 'operator_id' => $opId];
    }
    return [array_values($operators), $routes];
}

/** 站牌：Stop 有朝向；StopOfRoute 裡有、Stop 沒有的站牌也補進來 */
function parse_bus_stops(string $city, $stopsRaw, $stopOfRouteRaw): array
{
    $stops = [];
    $add = function (array $s, ?string $bearing) use (&$stops, $city) {
        $r = station_row($s['StopUID'] ?? null, $s['StopName'] ?? null, lonlat($s, 'StopPosition'));
        if ($r && !isset($stops[$r['station_id']])) {
            $stops[$r['station_id']] = ['stop_id' => $r['station_id'], 'city' => $city, 'name_zh' => $r['name_zh'],
                'name_en' => $r['name_en'], 'search' => $r['search'], 'bearing' => $bearing,
                'station_id' => ($s['StationID'] ?? null) ?: null, 'lng' => $r['lng'], 'lat' => $r['lat']];
        }
    };
    foreach (unwrap($stopsRaw) as $s) {
        $add($s, trim((string) ($s['Bearing'] ?? '')) ?: null);
    }
    foreach (unwrap($stopOfRouteRaw) as $route) {
        foreach ($route['Stops'] ?? [] as $s) {
            $add($s, null);
        }
    }
    return array_values($stops);
}

function parse_route_stops($stopOfRouteRaw, array $routes, array $stops): array
{
    $out = [];
    foreach (unwrap($stopOfRouteRaw) as $route) {
        $uid = $route['RouteUID'] ?? null;
        $dir = to_int($route['Direction'] ?? null, 0);
        if (!isset($routes[$uid])) {
            continue;
        }
        $list = $route['Stops'] ?? [];
        usort($list, fn($a, $b) => to_int($a['StopSequence'] ?? 0, 0) <=> to_int($b['StopSequence'] ?? 0, 0));
        foreach ($list as $s) {
            $seq = to_int($s['StopSequence'] ?? null, 0);
            $key = "$uid|$dir|$seq";
            if (!isset($stops[$s['StopUID'] ?? '']) || isset($out[$key])) {
                continue;  // 同一條路線不同支線的站序重複時，留第一個（通常是主線）
            }
            $out[$key] = ['route_id' => $uid, 'direction' => $dir, 'sequence' => $seq, 'stop_id' => $s['StopUID']];
        }
    }
    return array_values($out);
}

/** 從公車班表整理出每條路線、每個方向、每種營運日在起點站的首班、末班 */
function parse_bus_hours($raw, array $routes): array
{
    $groups = [];
    $minutes = function (string $t) {  // 凌晨的末班車算成前一天的延續
        [$h, $m] = array_map('intval', explode(':', $t));
        return $h * 60 + $m + ($h < 4 ? 1440 : 0);
    };
    $add = function ($route, $dir, $service, $start, $end, $headway = null) use (&$groups) {
        if (!$start || !$end) {
            return;
        }
        $key = "$route|$dir|" . service_day_label($service ?: []);
        $groups[$key]['first'][] = $start;
        $groups[$key]['last'][] = $end;
        if ($headway) {
            $groups[$key]['headway'][] = $headway;
        }
    };
    foreach (unwrap($raw) as $r) {
        $route = $r['RouteUID'] ?? null;
        $dir = to_int($r['Direction'] ?? null, 0);
        if (!isset($routes[$route])) {
            continue;
        }
        foreach ($r['Frequencys'] ?? [] as $f) {
            $mins = array_filter([$f['MinHeadwayMins'] ?? null, $f['MaxHeadwayMins'] ?? null], fn($x) => is_numeric($x) && $x > 0);
            $add($route, $dir, $f['ServiceDay'] ?? null, hhmm($f['StartTime'] ?? null), hhmm($f['EndTime'] ?? null),
                $mins ? array_sum($mins) / count($mins) : null);
        }
        foreach ($r['Timetables'] ?? [] as $trip) {
            $stops = $trip['StopTimes'] ?? [];
            usort($stops, fn($a, $b) => to_int($a['StopSequence'] ?? 0, 0) <=> to_int($b['StopSequence'] ?? 0, 0));
            if ($stops) {
                $t = hhmm($stops[0]['DepartureTime'] ?? $stops[0]['ArrivalTime'] ?? null);
                $add($route, $dir, $trip['ServiceDay'] ?? null, $t, $t);
            }
        }
    }
    $out = [];
    foreach ($groups as $key => $g) {
        [$route, $dir, $day] = explode('|', $key, 3);
        usort($g['first'], fn($a, $b) => $minutes($a) <=> $minutes($b));
        usort($g['last'], fn($a, $b) => $minutes($a) <=> $minutes($b));
        $out[] = ['route_id' => $route, 'direction' => (int) $dir, 'service_day' => $day, 'first_time' => $g['first'][0],
            'last_time' => end($g['last']),
            'headway' => !empty($g['headway']) ? round(array_sum($g['headway']) / count($g['headway']), 1) : null];
    }
    return $out;
}

// ---------- 轉乘站區 ----------

function hub_name(string $name): string
{
    foreach (['火車站', '車站', '站'] as $suffix) {
        if (str_ends_with($name, $suffix) && mb_strlen($name) > mb_strlen($suffix)) {
            $name = mb_substr($name, 0, mb_strlen($name) - mb_strlen($suffix));
            break;
        }
    }
    return $name . '站區';
}

/**
 * 距離 radius 公尺內的軌道車站連成同一個站區（並查集：A 靠近 B、B 靠近 C，三個就同一區）。
 * $stations：[['kind','table','id','name','name_en','lng','lat'], ...]
 * 回傳：[['hub_id','name_zh','name_en','lng','lat','members' => [[table, id, walk_time], ...]], ...]
 */
function cluster_hubs(array $stations, float $radius = HUB_RADIUS): array
{
    $parent = range(0, max(0, count($stations) - 1));
    $find = function (int $i) use (&$parent) {
        while ($parent[$i] !== $i) {
            $parent[$i] = $parent[$parent[$i]];
            $i = $parent[$i];
        }
        return $i;
    };
    $cell = $radius / 111000 * 1.2;  // 格網加速：只比較相鄰格子裡的車站
    $grid = [];
    foreach ($stations as $i => $s) {
        $grid[(int) floor($s['lng'] / $cell) . ',' . (int) floor($s['lat'] / $cell)][] = $i;
    }
    foreach ($grid as $key => $members) {
        [$gx, $gy] = array_map('intval', explode(',', $key));
        $near = [];
        for ($dx = -1; $dx <= 1; $dx++) {
            for ($dy = -1; $dy <= 1; $dy++) {
                foreach ($grid[($gx + $dx) . ',' . ($gy + $dy)] ?? [] as $j) {
                    $near[] = $j;
                }
            }
        }
        foreach ($members as $i) {
            foreach ($near as $j) {
                if ($j > $i && distance_m($stations[$i]['lat'], $stations[$i]['lng'], $stations[$j]['lat'], $stations[$j]['lng']) <= $radius) {
                    $parent[$find($i)] = $find($j);
                }
            }
        }
    }
    $groups = [];
    foreach ($stations as $i => $s) {
        $groups[$find($i)][] = $s;
    }
    $priority = ['tra' => 0, 'thsr' => 1, 'metro' => 2, 'lightrail' => 3];
    $hubs = [];
    foreach ($groups as $members) {
        usort($members, fn($a, $b) => [$priority[$a['kind']] ?? 9, mb_strlen($a['name']), $a['id']]
            <=> [$priority[$b['kind']] ?? 9, mb_strlen($b['name']), $b['id']]);
        $main = $members[0];
        $lng = array_sum(array_column($members, 'lng')) / count($members);
        $lat = array_sum(array_column($members, 'lat')) / count($members);
        $hubs[] = ['hub_id' => "hub-{$main['kind']}-{$main['id']}", 'name_zh' => hub_name($main['name']),
            'name_en' => !empty($main['name_en']) ? $main['name_en'] . ' Hub' : null, 'lng' => $lng, 'lat' => $lat,
            'members' => array_map(fn($s) => [$s['table'], $s['id'],
                (int) round(distance_m($s['lat'], $s['lng'], $lat, $lng) / WALK_SPEED) + RAIL_OVERHEAD], $members)];
    }
    usort($hubs, fn($a, $b) => strcmp($a['hub_id'], $b['hub_id']));
    return $hubs;
}

/** 資料表的車站代碼 → 站點代碼，例如 metro_station 的 TRTC-BL12 → metro:TRTC:BL12 */
function place_id_of(string $table, string $id): string
{
    if ($table === 'metro_station') {
        [$op, $code] = explode('-', $id, 2);
        return "metro:$op:$code";
    }
    return str_replace('_station', '', $table) . ":$id";
}

/** 站區裡任兩個軌道車站之間要走多久：有 TDX 官方轉乘時間用官方的，其他用距離估算 */
function transfer_paths(array $hubs, array $stations, array $official): array
{
    $out = [];
    foreach ($hubs as $h) {
        foreach ($h['members'] as [$ta, $ia]) {
            foreach ($h['members'] as [$tb, $ib]) {
                if ($ta === $tb && $ia === $ib) {
                    continue;
                }
                if ($ta === 'metro_station' && $tb === 'metro_station' && isset($official["$ia>$ib"])) {
                    [$sec, $src] = [$official["$ia>$ib"], 'TDX'];
                } else {
                    $a = $stations["$ta|$ia"];
                    $b = $stations["$tb|$ib"];
                    $sec = (int) round(distance_m($a['lat'], $a['lng'], $b['lat'], $b['lng']) / WALK_SPEED) + 2 * RAIL_OVERHEAD;
                    $src = '估算';
                }
                $out[] = ['hub_id' => $h['hub_id'], 'from_id' => place_id_of($ta, $ia), 'to_id' => place_id_of($tb, $ib),
                    'walk_time' => $sec, 'source' => $src];
            }
        }
    }
    return $out;
}

/** 公車站牌、YouBike 站歸到最近的站區（300 公尺內）：回傳 [id => [hub_id, walk_time]] */
function assign_to_hubs(array $points, array $hubs, float $radius = HUB_MEMBER_RADIUS): array
{
    $cell = $radius / 111000 * 1.2;
    $grid = [];
    foreach ($hubs as $i => $h) {
        $grid[(int) floor($h['lng'] / $cell) . ',' . (int) floor($h['lat'] / $cell)][] = $i;
    }
    $out = [];
    foreach ($points as $p) {
        $gx = (int) floor($p['lng'] / $cell);
        $gy = (int) floor($p['lat'] / $cell);
        $best = null;
        for ($dx = -1; $dx <= 1; $dx++) {
            for ($dy = -1; $dy <= 1; $dy++) {
                foreach ($grid[($gx + $dx) . ',' . ($gy + $dy)] ?? [] as $i) {
                    $d = distance_m($p['lat'], $p['lng'], $hubs[$i]['lat'], $hubs[$i]['lng']);
                    if ($d <= $radius && ($best === null || $d < $best[1])) {
                        $best = [$i, $d];
                    }
                }
            }
        }
        if ($best) {
            $out[$p['id']] = [$hubs[$best[0]]['hub_id'], (int) round($best[1] / WALK_SPEED)];
        }
    }
    return $out;
}
