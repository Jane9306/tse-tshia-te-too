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
                $via[] = ['name' => $p['name'], 'time' => maas_iso(maas_time(pick($end, 'time')))];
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
        $leg['mode'] = 'station';
        $leg['name'] = in_array($next, RAIL_MODES, true) ? '進站' : (in_array($prev, RAIL_MODES, true) ? '出站' : '站內步行');
        $leg['fare'] = null;
        unset($leg['via']);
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
            $seen[$j['id']] ??= $j;
        }
    }
    return maas_sort(array_values($seen));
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
        if (!in_array($l['mode'], QUIET_MODES, true)) {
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
            if (in_array($j['legs'][$k]['mode'], ['walk', 'station'], true)) {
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
    try {
        [$params, $raw] = maas_fetch($o, $d, $when, $arriveBy, $count, $opts, $now);
    } catch (AppError $e) {
        if (empty($opts['bike']) || !str_contains($e->getMessage(), '40001')) {
            throw $e;
        }
        $opts['bike'] = false;
        $warnings[] = 'TDX 這次不接受「頭尾段騎 YouBike」，改用步行規劃';
        [$params, $raw] = maas_fetch($o, $d, $when, $arriveBy, $count, $opts, $now);
    }
    $journeys = maas_parse_response($raw);
    $alive = fn($js) => array_values(array_filter($js, fn($j) => !$j['depart'] || maas_time($j['depart']) >= $now->modify('-1 minute')));
    if (!$arriveBy) {
        $journeys = $alive($journeys) ?: $journeys;
    }
    for ($q = 1; $q < MAAS_QUERIES && $journeys && count($journeys) < $count; $q++) {
        $times = array_filter(array_map(fn($j) => maas_time($arriveBy ? $j['arrive'] : $j['depart']), $journeys));
        if (!$times) {
            break;
        }
        $moment = $arriveBy ? min($times)->modify('-1 minute') : max($times)->modify('+1 minute');
        if ($arriveBy && $moment <= $now) {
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
            break;
        }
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
    if (!$journeys && is_array($raw) && ($msg = pick($raw, 'message', 'Message'))) {
        $warnings[] = (string) $msg;
    }
    return ['journeys' => $journeys, 'query' => $params, 'warnings' => $warnings, 'generated' => iso_time(now_taipei())];
}
