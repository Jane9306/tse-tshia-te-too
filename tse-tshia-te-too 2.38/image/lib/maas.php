<?php
// 跨運具路線規劃：呼叫 TDX「公共運輸旅運規劃」API（公車、臺鐵、高鐵、捷運、輕軌、渡輪、纜車、YouBike），
// 整理成前端好用的格式：{journeys: [{depart, arrive, duration, transfers, walk_m, fare, modes, legs: [...]}]}
// TDX 回傳：{data: {routes: [{sections: [{type, departure, arrival, transport, agency, intermediateStops, travelSummary, polyline}]}]}}
require_once __DIR__ . '/polyline.php';

const LINE_COLORS_BY_NAME = [
    '板南' => '#0070BD', '文湖' => '#C48C31', '淡水信義' => '#E3002C', '信義' => '#E3002C', '淡水' => '#E3002C',
    '松山新店' => '#008659', '新店' => '#008659', '松山' => '#008659', '中和新蘆' => '#F8B61C', '環狀' => '#FFDB00',
    '淡海' => '#E54C3C', '安坑' => '#C3B091', '機場' => '#8246AF', '綠線' => '#8EC31F', '紅線' => '#E20B65',
    '橘線' => '#FAA73F', '環狀輕軌' => '#7CBD52', '輕軌' => '#7CBD52', '貓空纜車' => '#77BC1F',
];
const MODE_RULES = [
    ['thsr', ['高鐵', 'highspeed', 'thsr', 'high_speed']],
    ['lightrail', ['輕軌', 'lightrail', 'light_rail', 'tram']],
    ['metro', ['捷運', 'subway', 'metro', 'mrt', 'monorail', 'citytrain']],
    ['cable', ['纜車', 'aerial', 'gondola', 'cable', 'inclined']],
    ['ferry', ['渡輪', '客輪', '交通船', 'ferry', 'boat']],
    ['bike', ['youbike', '自行車', '單車', 'bicycle', 'bike', '微笑單車']],
    ['bus', ['公車', '客運', '巴士', 'bus', 'coach']],
    ['tra', ['臺鐵', '台鐵', '自強', '莒光', '區間', '普悠瑪', '太魯閣', '復興', 'intercity', 'regionaltrain', 'interregional', 'train', 'rail']],
];
const MODE_TOKENS = ['tra' => 'tra', 'thsr' => 'thsr', 'hsr' => 'thsr', 'lrt' => 'lightrail', 'mrt' => 'metro'];
const QUIET_MODES = ['walk', 'wait', 'station'];
const RAIL_MODES = ['metro', 'lightrail', 'tra', 'thsr'];
// 轉乘檢查（r12 驗收單 P0-02）：兩段搭乘之間，下車點和上車點直線距離超過這個值，就不是「站內轉乘」，要出站走過去
const TRANSFER_SAME_STATION_M = 400;
const WALK_SPEED_MPS = 1.2;     // 轉乘走路的速度（約時速 4.3 公里，帶行李、找出口）
const WALK_DETOUR = 1.25;       // 實際走的路比直線長
const RAIL_GATE_S = 90;         // 出站或進站各約 1.5 分鐘（找出口、刷卡、下到月台）

/** 依序找第一個有值的欄位 */
function pick($obj, string ...$keys)
{
    if (!is_array($obj)) {
        return null;
    }
    foreach ($keys as $k) {
        if (isset($obj[$k]) && $obj[$k] !== '') {
            return $obj[$k];
        }
    }
    return null;
}

/** '2026-12-03T13:05:00'（沒有時區）當成臺灣時間 */
function maas_time($text): ?DateTimeImmutable
{
    if (!is_string($text) || $text === '') {
        return null;
    }
    try {
        return (new DateTimeImmutable($text, new DateTimeZone('Asia/Taipei')))->setTimezone(new DateTimeZone('Asia/Taipei'));
    } catch (Exception $e) {
        return null;
    }
}

function maas_iso(?DateTimeImmutable $t): ?string
{
    return $t ? $t->format('Y-m-d\TH:i:sP') : null;
}

function maas_place($end): array
{
    $place = pick($end, 'place') ?? [];
    $loc = pick($place, 'location', 'originalLocation') ?? [];
    $lat = pick($loc, 'lat', 'Lat') ?? pick($place, 'lat');
    $lon = pick($loc, 'lng', 'lon', 'Lng', 'Lon') ?? pick($place, 'lng', 'lon');
    $name = pick($place, 'name', 'Name') ?? '';
    if (is_array($name)) {
        $name = $name['Zh_tw'] ?? $name['En'] ?? '';
    }
    $parts = station_name_parts((string) $name);  // 「中正紀念堂站_G10_R08」→ 中正紀念堂＋站碼
    $out = ['name' => $parts['name'], 'lat' => is_numeric($lat) ? (float) $lat : null, 'lon' => is_numeric($lon) ? (float) $lon : null];
    if ($parts['codes']) {
        $out['codes'] = $parts['codes'];
    }
    return $out;
}

function maas_match(string $text): ?string
{
    foreach (MODE_RULES as [$mode, $words]) {
        foreach ($words as $w) {
            if (mb_stripos($text, $w) !== false) {
                return $mode;
            }
        }
    }
    return null;
}

/** 這一段是哪種運具：先看 TDX 的 mode／category，看不出來才看路線名稱（公車常叫「捷運○○站」，只看名稱會誤判） */
function maas_classify(string $type, array $transport, string $agency): string
{
    $t = strtolower($type);
    if (in_array($t, ['pedestrian', 'walk', 'walking'], true)) {
        return 'walk';
    }
    if (in_array($t, ['bicycle', 'bike', 'cycling'], true)) {
        return 'bike';
    }
    $primary = strtolower(implode(' ', array_filter([$transport['mode'] ?? null, $transport['category'] ?? null, $transport['type'] ?? null], 'is_string')));
    foreach (preg_split('/[^a-z]+/', $primary) as $tok) {
        if (isset(MODE_TOKENS[$tok])) {
            return MODE_TOKENS[$tok];
        }
    }
    if ($primary !== '' && ($m = maas_match($primary))) {
        return $m;
    }
    $text = strtolower(implode(' ', array_filter([$transport['mode'] ?? null, $transport['category'] ?? null, $transport['name'] ?? null,
        $transport['shortName'] ?? null, $transport['longName'] ?? null, $agency], 'is_string')));
    if ($m = maas_match($text)) {
        return $m;
    }
    return ($t === 'transit' || $transport) ? 'transit' : 'walk';
}

function maas_line_color(string $mode, array $transport, string $line): ?string
{
    if ($mode === 'bus') {
        return null;  // 公車一律用 App 的公車色
    }
    $c = trim((string) (pick($transport, 'color', 'route_color', 'Color') ?? ''));
    if (preg_match('/^#?[0-9A-Fa-f]{6}$/', $c)) {
        return '#' . strtoupper(ltrim($c, '#'));
    }
    if (in_array($mode, ['metro', 'lightrail', 'cable'], true)) {
        foreach (LINE_COLORS_BY_NAME as $k => $v) {
            if (mb_strpos($line, $k) !== false) {
                return $v;
            }
        }
    }
    return null;
}

function fare_value($obj): ?float
{
    if ($obj === null || $obj === '') {
        return null;
    }
    if (is_int($obj) || is_float($obj)) {
        return (float) $obj;
    }
    if (is_string($obj)) {
        return preg_match('/\d+(\.\d+)?/', $obj, $m) ? (float) $m[0] : null;
    }
    if (is_array($obj) && array_is_list($obj)) {
        $vals = array_filter(array_map('fare_value', $obj), fn($v) => $v !== null);
        return $vals ? array_sum($vals) : null;
    }
    if (is_array($obj)) {
        foreach (['price', 'Price', 'value', 'Value', 'amount', 'Amount', 'fare', 'Fare', 'total', 'Total'] as $k) {
            if (array_key_exists($k, $obj) && ($v = fare_value($obj[$k])) !== null) {
                return $v;
            }
        }
    }
    return null;
}

function maas_parse_leg(array $section): array
{
    $dep = pick($section, 'departure') ?? [];
    $arr = pick($section, 'arrival') ?? [];
    $transport = pick($section, 'transport') ?? [];
    $agency = (string) (pick(pick($section, 'agency') ?? [], 'name') ?? '');
    $kind = strtolower((string) (pick($section, 'type') ?? ''));
    $mode = in_array($kind, ['waiting', 'wait', 'transfer_wait'], true) ? 'wait' : maas_classify($kind, is_array($transport) ? $transport : [], $agency);
    $t0 = maas_time(pick($dep, 'time'));
    $t1 = maas_time(pick($arr, 'time'));
    $summary = pick($section, 'travelSummary', 'summary') ?? [];
    $duration = $t0 && $t1 ? $t1->getTimestamp() - $t0->getTimestamp() : (isset($summary['duration']) ? (int) $summary['duration'] : null);
    $distance = pick($summary, 'length', 'distance');
    $a = maas_place($dep);
    $b = maas_place($arr);
    $line = trim((string) (pick($transport, 'shortName', 'name', 'longName') ?? ''));
    $full = trim((string) (pick($transport, 'name', 'longName') ?? $line));
    $stops = pick($section, 'intermediateStops', 'stops');
    $geometry = decode_any(pick($section, 'polyline', 'geometry', 'shape'));
    if (!$geometry && $a['lon'] !== null && $b['lon'] !== null) {  // 沒有形狀：上車站 → 沿途各站 → 下車站
        $geometry = [[$a['lon'], $a['lat']]];
        foreach (is_array($stops) ? $stops : [] as $s) {
            $p = maas_place(pick($s, 'departure', 'arrival') ?? []);
            if ($p['lon'] !== null) {
                $geometry[] = [$p['lon'], $p['lat']];
            }
        }
        $geometry[] = [$b['lon'], $b['lat']];
    }
    $quiet = in_array($mode, ['walk', 'wait'], true);
    $leg = ['mode' => $mode, 'line' => $quiet ? '' : $line, 'name' => $quiet ? '' : $full,
        'headsign' => trim((string) (pick($transport, 'headsign', 'Headsign') ?? '')), 'operator' => trim($agency),
        'color' => maas_line_color($mode, is_array($transport) ? $transport : [], "$line $full"),
        'from' => $a + ['time' => maas_iso($t0)], 'to' => $b + ['time' => maas_iso($t1)],
        'duration' => $duration, 'distance' => is_numeric($distance) ? (int) round((float) $distance) : null,
        'stops' => is_array($stops) ? count($stops) + 1 : null,
        'fare' => fare_value(pick($section, 'fares', 'fare', 'Fares', 'Fare', 'price', 'Price')) ?? fare_value(pick($transport, 'fare', 'fares', 'price')),
        'geometry' => array_map(fn($p) => [round($p[0], 6), round($p[1], 6)], $geometry)];
    if (!$quiet) {
        $via = [];
        foreach (is_array($stops) ? $stops : [] as $s) {
            $end = pick($s, 'departure', 'arrival') ?? [];
            $p = maas_place($end);
            if ($p['name'] !== '') {
                $via[] = ['name' => $p['name'], 'time' => maas_iso(maas_time(pick($end, 'time'))), 'lat' => $p['lat'], 'lon' => $p['lon']];
            }
        }
        if ($via && $via[0]['name'] === $a['name']) {
            array_shift($via);
        }
        if ($via && end($via)['name'] === $b['name']) {
            array_pop($via);
        }
        $leg['via'] = $via;
    }
    if ($mode === 'tra') {
        $leg['train_no'] = preg_match('/(?<!\d)(\d{1,4})(?!\d)/', (pick($transport, 'number', 'trainNo', 'TrainNo') ?? '') . " $line $full", $m) ? $m[1] : null;
    }
    return $leg;
}

/** TDX 把「從出口走到月台」列成沒有路線名稱的大眾運輸：改成「進站」「出站」，不算一次搭車 */
function maas_mark_station_legs(array &$legs): void
{
    foreach ($legs as $i => &$leg) {
        if ($leg['mode'] !== 'transit' || $leg['line'] !== '') {
            continue;
        }
        $next = $legs[$i + 1]['mode'] ?? null;
        $prev = $legs[$i - 1]['mode'] ?? null;
        $leg['fare'] = null;
        unset($leg['via']);
        if (in_array($next, RAIL_MODES, true) || in_array($prev, RAIL_MODES, true)) {
            $leg['mode'] = 'station';
            $leg['name'] = in_array($next, RAIL_MODES, true) ? '進站' : '出站';
            continue;
        }
        // 旁邊不是軌道：其實是走路或騎車（頭尾段騎 YouBike 時，TDX 有時也這樣標）
        $dist = $leg['distance'] ?? (int) round(flat_distance([$leg['from']['lon'] ?? 0, $leg['from']['lat'] ?? 0], [$leg['to']['lon'] ?? 0, $leg['to']['lat'] ?? 0]) * 1.3);
        $leg['distance'] = $leg['distance'] ?? $dist;
        // 比走路快很多：頭尾段才可能是騎 YouBike；速度超過每秒 7 公尺（時速 25 公里）也不是騎車——當走路，之後檢查時間夠不夠
        $speed = $leg['duration'] > 0 ? $dist / $leg['duration'] : 0;
        $edge = $i === 0 || $i === count($legs) - 1;
        $leg['mode'] = $edge && $speed > 2.2 && $speed < 7 ? 'bike' : 'walk';
        $leg['name'] = '';
        $leg['line'] = '';
    }
}

/** 兩點直線距離（公尺）；缺座標回傳 null */
function maas_gap(array $a, array $b): ?float
{
    if (($a['lat'] ?? null) === null || ($b['lat'] ?? null) === null) {
        return null;
    }
    return distance_m((float) $a['lat'], (float) $a['lon'], (float) $b['lat'], (float) $b['lon']);
}

/**
 * 每一次轉乘都要真的接得上（驗收單 P0-02 的通用檢查，不看站名）：
 *   1. 相鄰兩段之間斷掉（上一段的終點和下一段的起點相距 400 公尺以上、中間什麼都沒有）：補一段走路。
 *   2. 兩段搭乘之間的「進站／出站／推成騎車」連接段跨了 400 公尺以上：其實是出站、走到另一站、再進站——
 *      改成走路段，距離至少是直線 × 1.25，標記「出站轉乘」（票價要分兩趟算）。
 *   3. 走路＋出入站的時間比兩班車之間的時間還長：趕不上，這個方案不能列（回傳 null 和原因）。
 * 回傳 [方案或 null, 原因]
 */
function maas_validate_journey(array $j): array
{
    $legs = $j['legs'];
    $time = fn($t) => ($x = maas_time($t)) ? $x->getTimestamp() : null;
    // 1. 斷掉的地方補走路
    $out = [];
    foreach ($legs as $i => $l) {
        $prev = $out ? $out[count($out) - 1] : null;
        if ($prev && $prev['mode'] !== 'wait' && $l['mode'] !== 'wait') {
            $d = maas_gap($prev['to'], $l['from']);
            if ($d !== null && $d > TRANSFER_SAME_STATION_M) {
                $out[] = ['mode' => 'walk', 'line' => '', 'name' => '', 'headsign' => '', 'operator' => '', 'color' => null,
                    'from' => $prev['to'], 'to' => $l['from'], 'duration' => (int) round($d * WALK_DETOUR / WALK_SPEED_MPS),
                    'distance' => (int) round($d * WALK_DETOUR), 'stops' => null, 'fare' => null,
                    'geometry' => [[$prev['to']['lon'], $prev['to']['lat']], [$l['from']['lon'], $l['from']['lat']]], 'inferred' => true, 'out_of_station' => true];
            }
        }
        $out[] = $l;
    }
    $legs = $out;
    // 2、3. 兩段搭乘之間
    $rides = [];
    foreach ($legs as $k => $l) {
        if (!in_array($l['mode'], ['walk', 'wait', 'station', 'bike'], true)) {
            $rides[] = $k;
        }
    }
    for ($r = 1; $r < count($rides); $r++) {
        $p = $rides[$r - 1];
        $q = $rides[$r];
        $A = $legs[$p];
        $B = $legs[$q];
        $d = maas_gap($A['to'], $B['from']);
        if ($d === null || $d <= TRANSFER_SAME_STATION_M) {
            continue;
        }
        $walkM = 0;
        $first = null;
        for ($k = $p + 1; $k < $q; $k++) {
            if (in_array($legs[$k]['mode'], ['walk', 'station', 'bike'], true)) {
                $legs[$k]['mode'] = 'walk';
                $legs[$k]['name'] = '';
                $legs[$k]['line'] = '';
                $legs[$k]['out_of_station'] = true;
                $walkM += (int) ($legs[$k]['distance'] ?? 0);
                $first ??= $k;
            }
        }
        $need = (int) round($d * WALK_DETOUR);
        if ($first !== null && $walkM < $need) {
            $legs[$first]['distance'] = (int) ($legs[$first]['distance'] ?? 0) + ($need - $walkM);  // 連接段寫的距離太短：補成至少直線 × 1.25
            $walkM = $need;
        }
        $needS = max($walkM, $need) / WALK_SPEED_MPS + (in_array($A['mode'], RAIL_MODES, true) ? RAIL_GATE_S : 0) + (in_array($B['mode'], RAIL_MODES, true) ? RAIL_GATE_S : 0);
        $t0 = $time($A['to']['time']);
        $t1 = $time($B['from']['time']);
        if ($t0 !== null && $t1 !== null && $t1 - $t0 < $needS) {
            return [null, sprintf('%s 到 %s 相距約 %s 公尺，要出站走過去（約 %d 分），但兩班車之間只有 %d 分', $A['to']['name'] ?: '下車處', $B['from']['name'] ?: '上車處',
                number_format($need), (int) ceil($needS / 60), (int) floor(($t1 - $t0) / 60))];
        }
        if ($first !== null) {  // 連接段寫的時間太短（例如 1.9 公里寫 3 分）：改成走得到的時間，前端的轉乘緩衝才算得對
            $have = 0;
            for ($k = $p + 1; $k < $q; $k++) {
                $have += $legs[$k]['mode'] === 'walk' ? (int) ($legs[$k]['duration'] ?? 0) : 0;
            }
            if ($have < $needS) {
                $legs[$first]['duration'] = (int) ($legs[$first]['duration'] ?? 0) + (int) round($needS - $have);
            }
        }
        $legs[$p]['exit_after'] = true;   // 出站轉乘：這兩段票價分開算
        $legs[$q]['enter_before'] = true;
    }
    $j['legs'] = $legs;
    $j['walk_m'] = array_sum(array_map(fn($l) => $l['mode'] === 'walk' ? ($l['distance'] ?? 0) : 0, $legs));
    return [$j, null];
}

function maas_parse_journey(array $route, int $index): ?array
{
    $sections = pick($route, 'sections', 'Sections') ?? [];
    if (!array_is_list($sections)) {
        $sections = [$sections];
    }
    $legs = array_map('maas_parse_leg', array_filter($sections, 'is_array'));
    if (!$legs) {
        return null;
    }
    $legs = array_values($legs);
    maas_mark_station_legs($legs);
    $depart = null;
    foreach ($legs as $l) {
        if ($l['from']['time']) { $depart = maas_time($l['from']['time']); break; }
    }
    $arrive = null;
    foreach (array_reverse($legs) as $l) {
        if ($l['to']['time']) { $arrive = maas_time($l['to']['time']); break; }
    }
    $duration = $depart && $arrive ? $arrive->getTimestamp() - $depart->getTimestamp()
        : (pick($route, 'travel_time', 'duration') ?? array_sum(array_map(fn($l) => $l['duration'] ?? 0, $legs)));
    $rides = array_values(array_filter($legs, fn($l) => !in_array($l['mode'], QUIET_MODES, true)));
    $transit = array_values(array_filter($rides, fn($l) => $l['mode'] !== 'bike'));
    $fare = fare_value(pick($route, 'fares', 'fare', 'Fares', 'Fare', 'price', 'Price', 'total_price'));
    $partial = false;
    if ($fare === null) {
        $legFares = array_map(fn($l) => $l['fare'], $transit);
        if (array_filter($legFares, fn($f) => $f !== null)) {
            $fare = array_sum(array_filter($legFares, fn($f) => $f !== null));
            $partial = in_array(null, $legFares, true);
        }
    }
    $key = implode('|', array_map(fn($l) => "{$l['mode']}:{$l['line']}:{$l['from']['time']}", $legs));
    return ['id' => substr(sha1($key), 0, 12), 'rank' => $index, 'depart' => maas_iso($depart), 'arrive' => maas_iso($arrive),
        'duration' => $duration !== null ? (int) $duration : null, 'transfers' => max(0, count($transit) - 1),
        'walk_m' => array_sum(array_map(fn($l) => $l['mode'] === 'walk' ? ($l['distance'] ?? 0) : 0, $legs)),
        'fare' => $fare !== null ? (int) round($fare) : null, 'fare_partial' => $partial,
        'modes' => array_column($rides, 'mode'), 'legs' => $legs, 'source' => 'tdx'];
}

function maas_parse_response($raw): array
{
    $routes = [];
    if (is_array($raw)) {
        $data = $raw['data'] ?? $raw;
        $routes = is_array($data) && !array_is_list($data) ? (pick($data, 'routes', 'Routes') ?? []) : (is_array($data) ? $data : []);
    }
    $out = [];
    foreach ($routes as $i => $r) {
        if (is_array($r) && ($j = maas_parse_journey($r, $i))) {
            [$ok, $why] = maas_validate_journey($j);
            if ($ok) {
                $out[$ok['id']] = $ok;
            } else {
                $GLOBALS['MAAS_REJECTED'][] = $why;
            }
        }
    }
    return maas_sort(array_values($out));
}

function maas_sort(array $js): array
{
    usort($js, fn($a, $b) => [$a['arrive'] ?? '', $a['duration'] ?? 0] <=> [$b['arrive'] ?? '', $b['duration'] ?? 0]);
    return $js;
}

function maas_merge(array ...$groups): array
{
    $seen = [];
    foreach ($groups as $g) {
        foreach ($g as $j) {
            $k = maas_ride_key($j);
            // 搭同幾班車的：留比較晚出門的（例如騎 YouBike 到同一站，可以晚一點出門）；一樣就留比較早到的
            if (!isset($seen[$k]) || [$j['depart'] ?? '', -strtotime($j['arrive'] ?? '')] > [$seen[$k]['depart'] ?? '', -strtotime($seen[$k]['arrive'] ?? '')]) {
                $seen[$k] = $j;
            }
        }
    }
    return maas_sort(array_values($seen));
}

/**
 * 同一班車的方案只留一個：看「搭哪幾班車」（路線＋上車時間），不看走路、騎 YouBike 幾點出門
 * （頭尾騎 YouBike 時，晚一分鐘查會得到同一班捷運、只是早一分鐘出門的方案）
 */
function maas_ride_key(array $j): string
{
    $rides = [];
    foreach ($j['legs'] as $l) {
        if (!in_array($l['mode'], QUIET_MODES, true) && $l['mode'] !== 'bike') {
            $rides[] = "{$l['mode']}:{$l['line']}@{$l['from']['time']}";
        }
    }
    return $rides ? implode('|', $rides) : 'id:' . $j['id'];
}

/** 方案裡有沒有搭某種運具（tra、thsr…） */
function maas_has_mode(array $js, string $mode): bool
{
    foreach ($js as $j) {
        foreach ($j['legs'] ?? [] as $l) {
            if (($l['mode'] ?? '') === $mode) {
                return true;
            }
        }
    }
    return false;
}

/** 這次查詢實際送給 TDX 的時間（maas_params 會往後推、進位到整分） */
function maas_query_time(?array $params): ?DateTimeImmutable
{
    $t = $params['depart'] ?? $params['arrival'] ?? null;
    return is_string($t) ? maas_time($t) : null;
}

/**
 * r12.2：起點騎 YouBike 時，TDX 會把「騎車」那段排在查詢時間之前（16:05 查、回 15:59 出門），整批都已經來不及。
 * 這時往後挪「被往前推的分鐘數」再查一次。回傳下一次要查的時間；不需要就回 null。
 */
function maas_catch_up_time(array $js, ?array $params, DateTimeImmutable $now): ?DateTimeImmutable
{
    if (!$js) {
        return null;
    }
    $starts = array_filter(array_map(fn($j) => maas_time($j['depart'] ?? null), $js));
    if (!$starts || min($starts) >= $now->modify('-1 minute')) {
        return null;
    }
    $req = maas_query_time($params) ?? $now;
    $base = max($req, $now);
    $shift = max(300, $req->getTimestamp() - min($starts)->getTimestamp());
    return $base->modify('+' . ($shift + 60) . ' seconds');
}

/** 下一次要查的時間：剛好錯過這個方案的第一班車（扣掉走到車站、騎車的時間，再加一分） */
function maas_next_query(array $j): ?DateTimeImmutable
{
    $access = 0;
    foreach ($j['legs'] as $l) {
        if (!in_array($l['mode'], QUIET_MODES, true) && $l['mode'] !== 'bike') {
            $t = maas_time($l['from']['time']);
            return $t ? $t->modify('-' . $access . ' seconds')->modify('+1 minute') : null;
        }
        if ($l['mode'] !== 'wait') {
            $access += (int) ($l['duration'] ?? 0);
        }
    }
    $t = maas_time($j['depart']);
    return $t ? $t->modify('+1 minute') : null;
}

/** 查詢參數：出發時間太接近現在 TDX 會拒絕，所以至少往後推幾分鐘（並進位到整分） */
function maas_params(array $o, array $d, ?DateTimeImmutable $when, bool $arriveBy, int $top, array $opts, DateTimeImmutable $now): array
{
    $earliest = $now->modify('+' . MAAS_DEPART_MARGIN_MIN . ' minutes');
    $t = $when ?? $earliest;
    if (!$arriveBy && $t < $earliest) {
        $t = $earliest;
    }
    if ((int) $t->format('s')) {
        $t = $t->setTime((int) $t->format('H'), (int) $t->format('i'))->modify('+1 minute');
    }
    $p = ['origin' => sprintf('%.6f,%.6f', $o[0], $o[1]), 'destination' => sprintf('%.6f,%.6f', $d[0], $d[1]), 'gc' => '1.0', 'top' => (string) $top,
        'transit' => $opts['transit'] ?? MAAS_TRANSIT, 'first_mile_mode' => maas_bike_end($opts, 'start') ? '3' : '0', 'last_mile_mode' => maas_bike_end($opts, 'end') ? '3' : '0',
        ($arriveBy ? 'arrival' : 'depart') => $t->format('Y-m-d\TH:i:s')];
    // r12.1「接受騎 YouBike 到車站」：頭尾騎車最多騎幾分鐘（讓規劃考慮騎到比較遠、但比較快的車站）。
    // TDX 不接受這兩個參數時（回 400），記下來以後不再送
    if (!empty($opts['bike']) && MAAS_BIKE_MINUTES > 0 && (state_read('maas')['bike_time'] ?? true) !== false) {
        if (maas_bike_end($opts, 'start')) {
            $p['first_mile_time'] = (string) MAAS_BIKE_MINUTES;
        }
        if (maas_bike_end($opts, 'end')) {
            $p['last_mile_time'] = (string) MAAS_BIKE_MINUTES;
        }
    }
    return $p;
}

/** 起點（start）、終點（end）要不要騎 YouBike：bike 是總開關；沒分開指定就兩端都騎（舊的寫法） */
function maas_bike_end(array $opts, string $end): bool
{
    if (empty($opts['bike'])) {
        return false;
    }
    $k = 'bike_' . $end;
    return array_key_exists($k, $opts) ? !empty($opts[$k]) : true;
}

/** 捷運、輕軌段：從線名（「板南線」「綠線」「BL」）找出是哪個系統的哪條線，前端用來打開捷運路線圖 */
function journeys_tag_metro(array &$journeys): void
{
    $lines = db_query('SELECT operator_id, code, name_zh FROM metro_line', [], true) ?? [];
    if (!$lines) {
        return;
    }
    require_once __DIR__ . '/legshape.php';
    $squash = fn($t) => preg_replace('/\s|捷運|輕軌|線$/u', '', (string) $t);
    foreach ($journeys as &$j) {
        foreach ($j['legs'] as &$l) {
            if (!in_array($l['mode'], ['metro', 'lightrail'], true)) {
                continue;
            }
            $text = $squash(trim(($l['line'] ?? '') . ' ' . ($l['name'] ?? '')));
            $cands = array_values(array_filter($lines, function ($m) use ($text, $squash) {
                $name = $squash($m['name_zh']);
                return $text !== '' && ($name !== '' && (mb_strpos($text, $name) !== false || mb_strpos($name, $text) !== false)
                    || strcasecmp($m['code'], $text) === 0);
            }));
            if (count($cands) > 1 && isset($l['from']['lat'], $l['from']['lon'])) {  // 同名的線（例如台北、高雄都有紅線）：看是哪個城市
                $ops = metro_operators_for(nearest_city((float) $l['from']['lat'], (float) $l['from']['lon']));
                $cands = array_values(array_filter($cands, fn($m) => in_array($m['operator_id'], $ops, true))) ?: $cands;
            }
            if ($cands) {
                $l['metro'] = ['operator' => $cands[0]['operator_id'], 'line' => $cands[0]['code']];
            }
        }
        unset($l);
    }
    unset($j);
}

/** 深夜（21 點後、5 點前）查不到時，改查最近的早上 5:30 */
/**
 * 深夜查不到車時，改從「最早的首班車」開始找：凌晨（0–4 點）找今天清晨，晚上 21 點後找明天清晨。
 * 用 04:30 而不是 05:30，才不會漏掉 05:00 左右的首班車；TDX 會回傳 04:30 之後最早能搭的班次。
 */
const MAAS_FIRST_TRAIN = [4, 30];
function maas_next_morning(DateTimeImmutable $t): ?DateTimeImmutable
{
    $h = (int) $t->format('G');
    if ($h >= 21) {
        return $t->modify('+1 day')->setTime(...MAAS_FIRST_TRAIN);
    }
    return $h < 5 ? $t->setTime(...MAAS_FIRST_TRAIN) : null;
}

/** 呼叫 TDX；方案數被拒絕（代碼 40001）就改小再試 */
function maas_fetch(array $o, array $d, ?DateTimeImmutable $when, bool $arriveBy, int $count, array $opts, DateTimeImmutable $now): array
{
    $cap = (int) (state_read('maas')['top_cap'] ?? min(MAAS_TOP_MAX, 10));
    $tops = array_values(array_unique([min($count, $cap), min($count, 5), min($count, 3)]));
    rsort($tops);
    $last = null;
    foreach ($tops as $i => $top) {
        $params = maas_params($o, $d, $when, $arriveBy, $top, $opts, $now);
        try {
            $raw = tdx_request(MAAS_URL, $params, 'high', false);
        } catch (AppError $e) {
            // TDX 的 400 包成「TDX 回應錯誤 HTTP 400」（狀態 502）
            if ((isset($params['first_mile_time']) || isset($params['last_mile_time'])) && str_contains($e->getMessage(), 'HTTP 400') && !str_contains($e->getMessage(), '40001')) {
                state_write('maas', array_merge(state_read('maas'), ['bike_time' => false]));  // 不支援騎車時間上限：不送再查一次
                unset($params['first_mile_time'], $params['last_mile_time']);
                $raw = tdx_request(MAAS_URL, $params, 'high', false);
                return [$params, $raw];
            }
            if (!str_contains($e->getMessage(), '40001')) {
                throw $e;
            }
            $last = $e;
            continue;
        }
        if ($i > 0) {
            state_write('maas', ['top_cap' => $top]);
        }
        return [$params, $raw];
    }
    throw new AppError('TDX 路線規劃不接受這組查詢（代碼 40001）', 502);
}

/** 這個方案最緊的一次轉乘還有幾分鐘（扣掉走路）；不用轉乘回傳 null */
function maas_transfer_slack(array $j): ?float
{
    $rides = [];
    foreach ($j['legs'] as $k => $l) {
        if (!in_array($l['mode'], QUIET_MODES, true) && $l['mode'] !== 'bike') {  // 騎 YouBike 到車站不算轉乘
            $rides[] = $k;
        }
    }
    $slack = null;
    for ($i = 1; $i < count($rides); $i++) {
        $a = $j['legs'][$rides[$i - 1]];
        $b = $j['legs'][$rides[$i]];
        $t0 = maas_time($a['to']['time']);
        $t1 = maas_time($b['from']['time']);
        if (!$t0 || !$t1) {
            continue;
        }
        $walk = 0;
        for ($k = $rides[$i - 1] + 1; $k < $rides[$i]; $k++) {
            if (in_array($j['legs'][$k]['mode'], ['walk', 'station', 'bike'], true)) {  // 中間騎 YouBike 的時間也要扣掉
                $walk += $j['legs'][$k]['duration'] ?? 0;
            }
        }
        $gap = ($t1->getTimestamp() - $t0->getTimestamp() - $walk) / 60;
        $slack = $slack === null ? $gap : min($slack, $gap);
    }
    return $slack;
}

/** 臺鐵段落補上即時誤點 */
function maas_attach_realtime(array &$journeys): void
{
    $need = false;
    foreach ($journeys as $j) {
        foreach ($j['legs'] as $l) {
            $need = $need || !empty($l['train_no']);
        }
    }
    if (!$need) {
        return;
    }
    try {
        require_once __DIR__ . '/rail.php';
        $live = rail_live('tra');
    } catch (AppError $e) {
        return;
    }
    foreach ($journeys as &$j) {
        foreach ($j['legs'] as &$l) {
            $info = $live[$l['train_no'] ?? ''] ?? null;
            if ($info) {
                $l['realtime'] = ['delay' => (int) round($info['delay']), 'station_id' => $info['station'], 'status' => $info['status']];
            }
        }
        unset($l);
    }
}

/**
 * 臺鐵、高鐵段補上車次、車種、經由（r12.1）：TDX 規劃常只給「基隆-嘉義」這種區間名稱。
 * 用今天的時刻表（地圖上的列車也用同一份，一天下載一次）找「這一站這個時間開、下車站這個時間到」的那班車。
 * 已經有車次的只補車種；找不到就維持原樣（不猜）。
 */
function maas_tag_rail_trains(array &$journeys): void
{
    // 站名寫法統一：臺→台、去掉括號（「臺北(TRA)」）、去掉「火車站／車站／站」
    $norm = fn($n) => preg_replace('/(火車站|車站|站)$/u', '', preg_replace('/\s*[（(][^）)]*[）)]\s*/u', '', str_replace('臺', '台', trim((string) $n))));
    $like = fn($x, $y) => $x !== '' && $y !== '' && ($x === $y || mb_strpos($x, $y) !== false || mb_strpos($y, $x) !== false);
    $hm = fn($iso) => ($t = maas_time($iso)) ? (int) $t->format('G') * 60 + (int) $t->format('i') : null;
    $models = [];
    foreach ($journeys as &$j) {
        foreach ($j['legs'] as &$l) {
            if (!in_array($l['mode'], ['tra', 'thsr'], true)) {
                continue;
            }
            $sys = $l['mode'];
            if (!array_key_exists($sys, $models)) {
                try {
                    require_once __DIR__ . '/rail.php';
                    $models[$sys] = rail_model($sys)['trains'];
                } catch (Throwable $e) {
                    $models[$sys] = null;
                }
            }
            if (!$models[$sys]) {
                continue;
            }
            $dep = $hm($l['from']['time'] ?? null);
            $arr = $hm($l['to']['time'] ?? null);
            $a = $norm($l['from']['name'] ?? '');
            $b = $norm($l['to']['name'] ?? '');
            $hit = null;
            foreach ($models[$sys] as $t) {
                if (!empty($l['train_no']) && ltrim($t['no'], '0') !== ltrim((string) $l['train_no'], '0')) {
                    continue;
                }
                $i = null;
                foreach ($t['stops'] as $k => $st) {
                    if ($i === null && $norm($st['name']) === $a && ($dep === null || abs(((int) round($st['dep'])) % 1440 - $dep) <= 1)) {
                        $i = $k;
                    } elseif ($i !== null && $norm($st['name']) === $b && ($arr === null || abs(((int) round($st['arr'])) % 1440 - $arr) <= 2)) {
                        $hit = $t;
                        break 2;
                    }
                }
                if (!empty($l['train_no']) && $i === null) {
                    $hit = $hit ?? $t;  // 車次對得上就好（站名寫法不同）
                }
            }
            if (!$hit && empty($l['train_no']) && $dep !== null && $arr !== null) {
                // r12.2：站名對不上（TDX 規劃和時刻表寫法不同）：放寬成「站名互相包含」、時間差 2 分內；只有一班符合才算，不猜
                $cands = [];
                foreach ($models[$sys] as $t) {
                    $i = null;
                    foreach ($t['stops'] as $k => $st) {
                        if ($i === null && $like($norm($st['name']), $a) && abs(((int) round($st['dep'])) % 1440 - $dep) <= 2) {
                            $i = $k;
                        } elseif ($i !== null && $like($norm($st['name']), $b) && abs(((int) round($st['arr'])) % 1440 - $arr) <= 2) {
                            $cands[] = $t;
                            break;
                        }
                    }
                }
                $hit = count($cands) === 1 ? $cands[0] : null;
            }
            if ($hit) {
                $l['train_no'] = $hit['no'];
                $l['train_type'] = rail_short_type((string) $hit['type'], $sys);
                $l['train_type_full'] = (string) $hit['type'];
                if (!empty($hit['via'])) {
                    $l['train_via'] = $hit['via'];
                }
                $l['train_route'] = $hit['from'] . '－' . $hit['to'];  // 這班車的起訖站（不只是這次搭的區間）
            }
        }
        unset($l);
    }
    unset($j);
}

/** 主程式：查 TDX，不夠 count 個就接著問更晚（抵達模式是更早）的班次 */
/**
 * 方案在不在使用者指定的時間範圍內（驗收單 P0-03、P0-04）：
 *   指定出發：方案的「出門時間」（第一段走路、騎車開始的時間）不能早於指定時間
 *   指定抵達：方案的「最後抵達」（含出站、走路、還車）不能晚於指定時間
 * 等於指定時間算在範圍內。沒有指定時間（現在出發）一律算。
 */
function maas_in_window(array $j, ?DateTimeImmutable $when, bool $arriveBy): bool
{
    if (!$when) {
        return true;
    }
    $t = maas_time($arriveBy ? $j['arrive'] : $j['depart']);
    if (!$t) {
        return false;
    }
    return $arriveBy ? $t <= $when : $t >= $when;
}

/**
 * 被別的方案完全比下去的就不列（驗收單 P0-04 的「等 92 分鐘」）：另一個方案出門晚 10 分鐘以上（或早到 10 分鐘以上）、
 * 抵達不晚、轉乘不多、走路不多（差 100 公尺內）、票價不貴（有一邊不知道就不比）。
 */
function maas_drop_dominated(array $js): array
{
    $ts = fn($t) => ($x = maas_time($t)) ? $x->getTimestamp() : null;
    $keep = [];
    foreach ($js as $x) {
        $xd = $ts($x['depart']);
        $xa = $ts($x['arrive']);
        $beaten = false;
        foreach ($js as $y) {
            if ($y === $x || $xd === null || $xa === null) {
                continue;
            }
            $yd = $ts($y['depart']);
            $ya = $ts($y['arrive']);
            if ($yd === null || $ya === null) {
                continue;
            }
            $better = ($yd - $xd >= 600 && $ya <= $xa) || ($yd >= $xd && $xa - $ya >= 600);
            $noWorse = $y['transfers'] <= $x['transfers'] && ($y['walk_m'] ?? 0) <= ($x['walk_m'] ?? 0) + 100
                && ($y['fare'] === null || $x['fare'] === null || $y['fare'] <= $x['fare']);
            if ($better && $noWorse) {
                $beaten = true;
                break;
            }
        }
        if (!$beaten) {
            $keep[] = $x;
        }
    }
    return $keep;
}

function maas_plan(array $o, array $d, ?DateTimeImmutable $when, bool $arriveBy, int $count, array $opts = [], int $minTransfer = 0): array
{
    $now = now_taipei();
    $warnings = [];
    $GLOBALS['MAAS_REJECTED'] = [];
    $alive = fn($js) => array_values(array_filter($js, fn($j) => !$j['depart'] || maas_time($j['depart']) >= $now->modify('-1 minute')));
    $inWin = fn($js) => array_values(array_filter($js, fn($j) => maas_in_window($j, $when, $arriveBy)));
    $usable = fn($js) => $arriveBy ? $inWin($js) : $alive($inWin($js));
    // TDX 找不到路線時回 404：先改成走路再試，深夜再改查明天早上
    $walk = array_merge($opts, ['bike' => false]);
    $tries = [[$when, $opts, null]];
    if (!empty($opts['bike'])) {
        $tries[] = [$when, $walk, '騎 YouBike 的路線找不到，改用步行規劃'];
    }
    $morning = $arriveBy ? null : maas_next_morning($when ?? $now);
    if ($morning) {
        $today = $morning->format('Y-m-d') === ($when ?? $now)->format('Y-m-d');
        $tries[] = [$morning, $walk, $today ? '這個時間已經沒有車，下面是今天清晨首班車起的班次'
            : '今晚已經沒有車可以到，下面是明天（' . $morning->format('n/j') . '）清晨首班車起的班次'];
    }
    $journeys = [];
    $params = $raw = null;
    $failure = null;
    require_once __DIR__ . '/progress.php';
    plan_progress('query', '向交通部 TDX 查詢');
    foreach ($tries as [$t, $o2, $note]) {
        try {
            [$params, $raw] = maas_fetch($o, $d, $t, $arriveBy, $count, $o2, $now);
        } catch (AppError $e) {
            if ($e->status !== 404 && !str_contains($e->getMessage(), '40001')) {
                throw $e;
            }
            $failure = $e;
            continue;
        }
        $journeys = maas_parse_response($raw);
        if (!$arriveBy) {
            $journeys = $alive($journeys) ?: $journeys;
        }
        if ($journeys) {
            $opts = $o2;
            if ($note) {
                $warnings[] = $note;
            }
            if ($t !== $when && $t !== null) {
                $when = $t;  // 改查清晨首班車：時間範圍跟著換成清晨
            }
            break;
        }
    }
    if (!$journeys && $params === null) {
        $gap = distance_m($o[0], $o[1], $d[0], $d[1]);
        if ($gap < 900) {
            throw new AppError('起點和終點只相距約 ' . (int) round($gap, -1) . ' 公尺，走路大約 ' . max(1, (int) round($gap / 75)) . ' 分鐘就到', 404);
        }
        throw new AppError('找不到大眾運輸路線：可能末班車已經開走，或起點、終點附近沒有站牌。可以改出發時間或換個地點再試一次', 404);
    }
    $lastReq = maas_query_time($params);
    // r12.2：查一次；整批都已經來不及（TDX 把騎車那段排在查詢時間之前）就往後挪再查一次，只留還趕得上的
    $fetchLive = function (?DateTimeImmutable $when2, array $opts2) use ($o, $d, $arriveBy, $count, $now, $alive, &$lastReq): array {
        [$p, $raw] = maas_fetch($o, $d, $when2, $arriveBy, $count, $opts2, $now);
        $js = maas_parse_response($raw);
        if ($arriveBy) {
            return $js;
        }
        if (!$alive($js) && ($later = maas_catch_up_time($js, $p, $now))) {
            try {
                [$p, $raw] = maas_fetch($o, $d, $later, $arriveBy, $count, $opts2, $now);
                $js = array_merge($js, maas_parse_response($raw));
            } catch (AppError $e) {
            }
        }
        $lastReq = max($lastReq ?? maas_query_time($p), maas_query_time($p));
        return $alive($js) ?: $js;
    };
    if (!$arriveBy && $journeys && !$alive($journeys) && ($later = maas_catch_up_time($journeys, $params, $now))) {
        plan_progress('more', '查更晚一點、還趕得上的班次');
        try {
            [$p2, $raw2] = maas_fetch($o, $d, $later, $arriveBy, $count, $opts, $now);
            $journeys = maas_merge($journeys, $alive(maas_parse_response($raw2)));
            $lastReq = max($lastReq, maas_query_time($p2));
        } catch (AppError $e) {
        }
    }
    // 「接受騎 YouBike 到車站」是「可以騎」不是「一定要騎」：也查一次走路到車站的走法，兩種一起比，留比較快的
    if (!empty($opts['bike']) && $journeys) {
        plan_progress('more', '也比較走路到車站的走法');
        try {
            $journeys = maas_merge($journeys, $fetchLive($t, array_merge($opts, ['bike' => false])));
        } catch (AppError $e) {
        }
    }
    // r12.2：長途時 TDX 常只給臺鐵（要把臺鐵關掉才看得到高鐵）。距離夠遠、可以搭高鐵、結果裡又沒有高鐵：
    // 多查一次「不搭臺鐵」，高鐵方案一起排；比較快的自然排在前面
    $modes = array_map('trim', explode(',', (string) ($opts['transit'] ?? MAAS_TRANSIT)));
    if ($journeys && MAAS_HSR_KM > 0 && in_array('3', $modes, true) && in_array('4', $modes, true)
        && !maas_has_mode($journeys, 'thsr') && distance_m($o[0], $o[1], $d[0], $d[1]) >= MAAS_HSR_KM * 1000) {
        plan_progress('more', '也比較搭高鐵的走法');
        try {
            $hsr = $fetchLive($t, array_merge($opts, ['transit' => implode(',', array_diff($modes, ['4']))]));
            $journeys = maas_merge($journeys, $hsr);
        } catch (AppError $e) {
        }
    }
    // 方案太少（例如只能搭捷運、頭尾騎 YouBike 時 TDX 常常只給一個）：再查更晚（指定抵達：更早）的班次補到至少 MAAS_MIN_OPTIONS 個
    $journeys = maas_merge($journeys);
    $skip = 0;  // 查了沒有新方案：下一次再往後（往前）跳
    $limit = fn() => count($usable($journeys)) < min($count, MAAS_MIN_OPTIONS) ? max(MAAS_QUERIES, MAAS_QUERIES_FEW) : MAAS_QUERIES;
    for ($q = 1; $q < $limit() && $journeys && count($usable($journeys)) < $count; $q++) {
        if ($arriveBy) {
            $times = array_filter(array_map(fn($j) => maas_time($j['arrive']), $journeys));
            $first = $times ? min($times) : null;
            if ($first && $when && $first > $when) {
                // 全部都晚到（TDX 的抵達時間常沒算出站、走到目的地）：往前推「晚到的分鐘數」再查
                $late = (int) ceil(($first->getTimestamp() - $when->getTimestamp()) / 60);
                $moment = $when->modify('-' . ($late + 1 + $skip) . ' minutes');
            } else {
                $moment = $first ? $first->modify('-' . (1 + $skip) . ' minutes') : null;
            }
        } else {
            $times = array_filter(array_map('maas_next_query', $alive($journeys) ?: $journeys));
            $moment = $times ? max($times)->modify('+' . $skip . ' minutes') : null;
            // r12.2：算出來的時間沒比上一次查的晚（出門時間已過、會被推回「現在＋幾分」），就從上一次往後跳，不重複查同一個時間
            if ($moment && $lastReq && $moment <= $lastReq) {
                $moment = $lastReq->modify('+' . (5 + $skip) . ' minutes');
            }
        }
        if (!$moment || ($arriveBy && $moment <= $now)) {
            break;
        }
        plan_progress('more', '目前 ' . count($usable($journeys)) . ' 個方案，再查一次');
        try {
            [$pMore, $more] = maas_fetch($o, $d, $moment, $arriveBy, $count, $opts, $now);
            $lastReq = $lastReq ? max($lastReq, maas_query_time($pMore)) : maas_query_time($pMore);
        } catch (AppError $e) {
            break;
        }
        $more = maas_parse_response($more);
        $merged = maas_merge($journeys, $arriveBy ? $more : $alive($more));
        if (count($merged) === count($journeys)) {
            $skip += 5;
            continue;
        }
        $skip = 0;
        $journeys = $merged;
    }
    $nRej = count(array_unique($GLOBALS['MAAS_REJECTED'] ?? []));
    plan_progress('check', '找到 ' . count($journeys) . ' 個方案' . ($nRej ? '，排除 ' . $nRej . ' 個接不上的轉乘' : ''));
    // 指定時間以外的方案另外放（「要提早出門」「會晚到」），不佔主要推薦、不參加「最早抵達」「車程最短」
    $outside = $when ? array_values(array_filter($journeys, fn($j) => !maas_in_window($j, $when, $arriveBy))) : [];
    $journeys = $when ? $inWin($journeys) : $journeys;
    // r12.2：出門時間已經過了、趕不上的不列（全部都趕不上才留著，前端會標「已經開了」）
    if (!$arriveBy) {
        $journeys = $alive($journeys) ?: $journeys;
    }
    $before = count($journeys);
    $journeys = maas_drop_dominated($journeys);
    if (count($journeys) < $before) {
        $warnings[] = '有 ' . ($before - count($journeys)) . ' 個方案出門比較早、卻沒有比較快到（例如要等很久轉車），已經省略';
    }
    if ($minTransfer > 0 && $journeys) {
        $roomy = array_values(array_filter($journeys, fn($j) => ($s = maas_transfer_slack($j)) === null || $s >= $minTransfer));
        if ($roomy) {
            $journeys = $roomy;
        } else {
            $warnings[] = "沒有轉乘時間都在 {$minTransfer} 分鐘以上的方案，先列出全部";
        }
    }
    $kept = $arriveBy ? array_slice($journeys, -$count) : array_slice($journeys, 0, $count);
    // r12.2：臺鐵、高鐵都有方案時，前幾名裡缺哪一種就補那一種最好的一個，兩種都看得到、自己比
    $ids = array_column($kept, 'id');
    foreach (['thsr', 'tra'] as $m) {
        if (maas_has_mode($kept, $m)) {
            continue;
        }
        $rest = array_values(array_filter($journeys, fn($j) => !in_array($j['id'], $ids, true) && maas_has_mode([$j], $m)));
        if ($rest) {
            $pick = $arriveBy ? end($rest) : $rest[0];
            $kept[] = $pick;
            $ids[] = $pick['id'];
        }
    }
    $journeys = maas_sort($kept);
    // 範圍外的：指定出發時，留最晚出門的幾個（最接近指定時間）；指定抵達時，留最早到的幾個
    $key = $arriveBy ? 'arrive' : 'depart';
    usort($outside, fn($a, $b) => strcmp($a[$key] ?? '', $b[$key] ?? ''));
    $outside = $arriveBy ? array_slice($outside, 0, 3) : array_slice($outside, -3);
    $all = array_merge($journeys, $outside);
    plan_progress('live', '');
    maas_tag_rail_trains($all);  // r12.1：臺鐵、高鐵段補上車次、車種（自強 152 次）
    maas_attach_realtime($all);
    try {
        journeys_tag_metro($all);
    } catch (Throwable $e) {
    }
    require_once __DIR__ . '/fares.php';
    plan_progress('fare', '');
    try {
        journeys_add_rail_fares($all);  // 臺鐵、高鐵的票價加進總車資
    } catch (Throwable $e) {
        error_log('鐵路票價：' . $e->getMessage());
    }
    try {
        journeys_add_metro_fares($all);  // 捷運、輕軌沒有票價的段補上（同一趟站內轉乘只算一次；出站轉乘分開算）
    } catch (Throwable $e) {
        error_log('捷運票價：' . $e->getMessage());
    }
    $journeys = array_slice($all, 0, count($journeys));
    $outside = array_slice($all, count($journeys));
    if (!$journeys && is_array($raw) && ($msg = pick($raw, 'message', 'Message'))) {
        $warnings[] = (string) $msg;
    }
    $rejected = array_values(array_unique($GLOBALS['MAAS_REJECTED'] ?? []));
    if ($rejected) {
        $warnings[] = '有 ' . count($rejected) . ' 個方案中途要出站走到另一站、時間來不及，已經拿掉（例如：' . $rejected[0] . '）';
    }
    if ($when && !$journeys && $outside) {
        $warnings[] = $arriveBy ? '沒有能在 ' . $when->format('H:i') . ' 前抵達的方案，下面列出最接近的（會晚到）'
            : '沒有 ' . $when->format('H:i') . ' 以後出門的方案，下面列出最接近的（要提早出門）';
    }
    return ['journeys' => $journeys, $arriveBy ? 'late' : 'early' => $outside, 'query' => $params, 'warnings' => $warnings,
        'when' => $when ? iso_time($when) : null, 'arrive_by' => $arriveBy, 'generated' => iso_time(now_taipei())];
}
