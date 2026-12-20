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
    return ['name' => trim((string) $name), 'lat' => is_numeric($lat) ? (float) $lat : null, 'lon' => is_numeric($lon) ? (float) $lon : null];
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
        $fast = $leg['duration'] > 0 && $dist / $leg['duration'] > 2.2;  // 比走路快很多：騎車
        $leg['mode'] = $fast ? 'bike' : 'walk';
        $leg['name'] = '';
        $leg['line'] = '';
    }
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
            $out[$j['id']] = $j;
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
            $seen[maas_ride_key($j)] ??= $j;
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
    return ['origin' => sprintf('%.6f,%.6f', $o[0], $o[1]), 'destination' => sprintf('%.6f,%.6f', $d[0], $d[1]), 'gc' => '1.0', 'top' => (string) $top,
        'transit' => $opts['transit'] ?? MAAS_TRANSIT, 'first_mile_mode' => !empty($opts['bike']) ? '3' : '0', 'last_mile_mode' => !empty($opts['bike']) ? '3' : '0',
        ($arriveBy ? 'arrival' : 'depart') => $t->format('Y-m-d\TH:i:s')];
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

/** 主程式：查 TDX，不夠 count 個就接著問更晚（抵達模式是更早）的班次 */
function maas_plan(array $o, array $d, ?DateTimeImmutable $when, bool $arriveBy, int $count, array $opts = [], int $minTransfer = 0): array
{
    $now = now_taipei();
    $warnings = [];
    $alive = fn($js) => array_values(array_filter($js, fn($j) => !$j['depart'] || maas_time($j['depart']) >= $now->modify('-1 minute')));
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
    // 方案太少（例如只能搭捷運、頭尾騎 YouBike 時 TDX 常常只給一個）：再查更晚（指定抵達：更早）的班次補到至少 MAAS_MIN_OPTIONS 個
    $journeys = maas_merge($journeys);
    $skip = 0;  // 查了沒有新方案：下一次再往後（往前）跳
    $limit = fn() => count($arriveBy ? $journeys : $alive($journeys)) < min($count, MAAS_MIN_OPTIONS) ? max(MAAS_QUERIES, MAAS_QUERIES_FEW) : MAAS_QUERIES;
    for ($q = 1; $q < $limit() && $journeys && count($journeys) < $count; $q++) {
        if ($arriveBy) {
            $times = array_filter(array_map(fn($j) => maas_time($j['arrive']), $journeys));
            $moment = $times ? min($times)->modify('-' . (1 + $skip) . ' minutes') : null;
        } else {
            $times = array_filter(array_map('maas_next_query', $journeys));
            $moment = $times ? max($times)->modify('+' . $skip . ' minutes') : null;
        }
        if (!$moment || ($arriveBy && $moment <= $now)) {
            break;
        }
        try {
            [, $more] = maas_fetch($o, $d, $moment, $arriveBy, $count, $opts, $now);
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
    if ($minTransfer > 0 && $journeys) {
        $roomy = array_values(array_filter($journeys, fn($j) => ($s = maas_transfer_slack($j)) === null || $s >= $minTransfer));
        if ($roomy) {
            $journeys = $roomy;
        } else {
            $warnings[] = "沒有轉乘時間都在 {$minTransfer} 分鐘以上的方案，先列出全部";
        }
    }
    $journeys = $arriveBy ? array_slice($journeys, -$count) : array_slice($journeys, 0, $count);
    maas_attach_realtime($journeys);
    try {
        journeys_tag_metro($journeys);
    } catch (Throwable $e) {
    }
    require_once __DIR__ . '/fares.php';
    try {
        journeys_add_rail_fares($journeys);  // 臺鐵、高鐵的票價加進總車資
    } catch (Throwable $e) {
        error_log('鐵路票價：' . $e->getMessage());
    }
    try {
        journeys_add_metro_fares($journeys);  // 捷運、輕軌沒有票價的段補上（同一趟站內轉乘只算一次）
    } catch (Throwable $e) {
        error_log('捷運票價：' . $e->getMessage());
    }
    if (!$journeys && is_array($raw) && ($msg = pick($raw, 'message', 'Message'))) {
        $warnings[] = (string) $msg;
    }
    return ['journeys' => $journeys, 'query' => $params, 'warnings' => $warnings, 'generated' => iso_time(now_taipei())];
}
