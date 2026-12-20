<?php
// 捷運、輕軌列車位置推估。
//
// 捷運沒有公開的列車 GPS，做法是：
//   1. 站間行駛時間（S2STravelTime）→ 每條路線（每個方向）依序停哪些站、從起點出發後幾秒到每一站。
//   2. 逐班時刻表（StationTimeTable）→ 今天每一班車幾點從哪一站開出。沒有時刻表的系統改用班距（Frequency）。
//   3. 有「到站看板」的系統（北捷 API、高雄捷運）用看板反推每台車的位置，比時刻表準。
//   4. 現在時間 − 發車時間 = 開了幾秒 → 在哪兩站之間、走了幾成 → 沿著軌道線型換成座標。
//
// 整理好的「路線模型」一天算一次存檔；第一次要向 TDX 抓 5 份資料，免費方案大約要 1 分鐘，
// 所以在背景跑（tools/build_metro.php），網頁先顯示「下載中」。

require_once __DIR__ . '/trtc.php';

const MAX_HOP_SECONDS = 20 * 60;   // 相鄰兩站超過 20 分鐘，幾乎一定是資料錯誤
const DEFAULT_BANDS = [[6 * 3600, 24 * 3600, 480]];  // 沒有班距資料：06:00～24:00 每 8 分鐘
// TDX 沒有班距資料的系統（輕軌）：用營運公司公告的大約班距
const DEFAULT_HEADWAY = ['NTDLRT' => 900, 'NTALRT' => 900, 'KLRT' => 900, 'TYMC' => 900];
// 沒有站間時間時，用距離 ÷ 平均速度（公尺/秒，含加減速）推估
const AVERAGE_SPEED = ['NTDLRT' => 5.5, 'NTALRT' => 6.0, 'KLRT' => 4.5, 'TYMC' => 13.0];

function metro_default_bands(string $op): array
{
    return isset(DEFAULT_HEADWAY[$op]) ? [[6 * 3600, 24 * 3600, DEFAULT_HEADWAY[$op]]] : DEFAULT_BANDS;
}

/** 沒有 S2S 站間時間的系統：用「路線車站」的站序組出路線（站間時間之後用距離推估） */
function metro_patterns_from_line_stations(array $stationOfLine, array $stations = []): array
{
    $patterns = [];
    foreach ($stationOfLine as $rec) {
        $list = $rec['Stations'] ?? [];
        usort($list, fn($a, $b) => to_int($a['Sequence'] ?? 0, 0) <=> to_int($b['Sequence'] ?? 0, 0));
        $seq = array_values(array_unique(array_map(fn($x) => (string) $x['StationID'], $list)));
        if (count($seq) < 2) {
            continue;
        }
        $line = (string) ($rec['LineID'] ?? $rec['LineNo'] ?? '');
        foreach (metro_split_branches($seq, $stations) as $part) {
            $patterns[] = ['line' => $line, 'route' => $line, 'stations' => $part, 'run' => array_fill(0, count($part) - 1, null),
                'dwell' => array_fill_keys($part, 25), 'mirrored' => false];
            $patterns[] = ['line' => $line, 'route' => $line, 'stations' => array_reverse($part), 'run' => array_fill(0, count($part) - 1, null),
                'dwell' => array_fill_keys($part, 25), 'mirrored' => true];
        }
    }
    return $patterns;
}

/**
 * 站序裡有「跳很遠」的地方（例如淡海輕軌把綠山線 V01–V11 和藍海線 V26–V28 排成一串）：
 * 不要畫一條直線把兩段硬連起來，改成分開的兩段；短的那段（分岔）接到主線上最近的車站（共線的接點）。
 * 沒有座標就照原本的站序。
 */
function metro_split_branches(array $seq, array $stations): array
{
    $pos = fn($id) => isset($stations[$id]) ? [$stations[$id]['lat'], $stations[$id]['lon']] : null;
    $gaps = [];
    for ($i = 0; $i + 1 < count($seq); $i++) {
        $a = $pos($seq[$i]);
        $b = $pos($seq[$i + 1]);
        $gaps[$i] = $a && $b ? distance_m($a[0], $a[1], $b[0], $b[1]) : null;
    }
    $known = array_values(array_filter($gaps, fn($g) => $g !== null));
    if (count($known) < 2) {
        return [$seq];
    }
    sort($known);
    $limit = max(2500, 4 * $known[intdiv(count($known), 2)]);
    $parts = [[$seq[0]]];
    foreach ($gaps as $i => $g) {
        if ($g !== null && $g > $limit) {
            $parts[] = [];
        }
        $parts[count($parts) - 1][] = $seq[$i + 1];
    }
    if (count($parts) === 1) {
        return [$seq];
    }
    usort($parts, fn($x, $y) => count($y) <=> count($x));
    $main = $parts[0];
    $out = [$main];
    foreach (array_slice($parts, 1) as $branch) {
        // 分岔的哪一端離主線比較近，就從那一端接上主線最近的車站（1.5 公里內才接）
        $best = null;
        foreach ([0, count($branch) - 1] as $end) {
            $pe = $pos($branch[$end]);
            foreach ($main as $m) {
                $pm = $pos($m);
                if ($pe && $pm && ($d = distance_m($pe[0], $pe[1], $pm[0], $pm[1])) < 1500 && (!$best || $d < $best[2])) {
                    $best = [$end, $m, $d];
                }
            }
        }
        if ($best) {
            $branch = $best[0] === 0 ? array_merge([$best[1]], $branch) : array_merge($branch, [$best[1]]);
        }
        if (count($branch) >= 2) {
            $out[] = $branch;
        }
    }
    return $out;
}

/** 路線的 LineID 不在「線」的清單裡（空白或寫法不同）：看車站大多屬於哪一條線，就改成那條線 */
function metro_normalize_lines(array $patterns, array $stationOfLine): array
{
    $lineOf = [];
    foreach ($stationOfLine as $rec) {
        $id = (string) ($rec['LineID'] ?? $rec['LineNo'] ?? '');
        foreach ($rec['Stations'] ?? [] as $st) {
            $lineOf[(string) ($st['StationID'] ?? '')][$id] = true;
        }
    }
    $known = [];
    foreach ($lineOf as $ids) {
        $known += $ids;
    }
    if (!$known) {
        return $patterns;
    }
    foreach ($patterns as &$p) {
        if (isset($known[$p['line']])) {
            continue;
        }
        $votes = [];
        foreach ($p['stations'] as $sid) {
            foreach (array_keys($lineOf[$sid] ?? []) as $id) {
                $votes[$id] = ($votes[$id] ?? 0) + 1;
            }
        }
        if ($votes) {
            arsort($votes);
            $p['line'] = (string) array_key_first($votes);
        }
    }
    unset($p);
    return $patterns;
}

/** 找不到座標的車站拿掉（前後兩段時間相加）；空著的站間時間用距離推估 */
function metro_fix_pattern(string $op, array $p, array $stations): ?array
{
    $keep = [];
    $run = [];
    $carry = 0;
    $unknown = false;
    foreach ($p['stations'] as $i => $sid) {
        if ($i > 0) {
            $rt = $p['run'][$i - 1];
            $unknown = $unknown || $rt === null;
            $carry += $rt ?? 0;
        }
        if (!isset($stations[$sid])) {
            continue;
        }
        if ($keep) {
            $run[] = $unknown ? null : $carry;
        }
        $keep[] = $sid;
        $carry = 0;
        $unknown = false;
    }
    if (count($keep) < 2 || count($keep) < count($p['stations']) / 2) {
        return null;
    }
    $speed = AVERAGE_SPEED[$op] ?? 9.0;
    foreach ($run as $i => $rt) {
        if ($rt === null) {
            $a = $stations[$keep[$i]];
            $b = $stations[$keep[$i + 1]];
            $run[$i] = max(60, (int) round(distance_m($a['lat'], $a['lon'], $b['lat'], $b['lon']) * 1.15 / $speed));
        }
    }
    return ['stations' => $keep, 'run' => $run] + $p;
}
const CLUSTER_SECONDS = 90;        // 看板推回來的發車時間相差 90 秒內算同一班
const MATCH_S = 75;                // 時刻表相鄰兩站對得上的誤差

// ---------- 靜態資料 → 路線模型 ----------

/** 站間行駛時間 → 每條營運路線的停靠順序。只有單一方向的路線，自動補上反方向 */
function metro_patterns(array $s2s, array &$warnings = []): array
{
    $patterns = [];
    $seen = [];
    foreach ($s2s as $rec) {
        $hops = $rec['TravelTimes'] ?? [];
        usort($hops, fn($a, $b) => to_int($a['Sequence'] ?? 0, 0) <=> to_int($b['Sequence'] ?? 0, 0));
        if (!$hops) {
            continue;
        }
        for ($i = 0; $i < count($hops) - 1; $i++) {
            if (($hops[$i]['ToStationID'] ?? null) !== ($hops[$i + 1]['FromStationID'] ?? null)) {
                continue 2;  // 站序不連續，資料有問題就跳過
            }
        }
        $seq = array_merge([(string) $hops[0]['FromStationID']], array_map(fn($h) => (string) $h['ToStationID'], $hops));
        $line = (string) ($rec['LineID'] ?? $rec['LineNo'] ?? '');
        $key = $line . '|' . implode(',', $seq);
        if (isset($seen[$key])) {
            continue;  // 同一條路線常因為不同服務日重複出現
        }
        $seen[$key] = true;
        $dwell = [];
        foreach ($hops as $h) {
            $dwell[(string) $h['FromStationID']] = to_int($h['StopTime'] ?? 0, 0);
        }
        $patterns[] = ['line' => $line, 'route' => (string) ($rec['RouteID'] ?? $line), 'stations' => $seq,
            'run' => array_map(function ($h) {
                $rt = to_int($h['RunTime'] ?? 0, 0);
                return $rt > 0 && $rt <= MAX_HOP_SECONDS ? $rt : null;  // 不合理的之後用距離推估
            }, $hops), 'dwell' => $dwell, 'mirrored' => false];
    }
    foreach ($patterns as $p) {
        $rev = array_reverse($p['stations']);
        $key = $p['line'] . '|' . implode(',', $rev);
        if (!isset($seen[$key])) {
            $seen[$key] = true;
            $patterns[] = ['stations' => $rev, 'run' => array_reverse($p['run']), 'mirrored' => true] + $p;
        }
    }
    return $patterns;
}

/** 每一站相對於起點的 [到站秒數, 離站秒數] */
function metro_offsets(array $p): array
{
    $t = 0;
    $out = [];
    $n = count($p['stations']);
    foreach ($p['stations'] as $i => $station) {
        $arrive = $t;
        $depart = $arrive + (($i > 0 && $i < $n - 1) ? ($p['dwell'][$station] ?? 0) : 0);
        $out[] = [$arrive, $depart];
        if ($i < count($p['run'])) {
            $t = $depart + max($p['run'][$i], 30);
        }
    }
    return $out;
}

/** 班距資料 → [星期幾 => [[開始秒, 結束秒, 班距秒], ...]]（同一天的時段不重疊） */
function metro_bands_by_day(array $records): array
{
    $days = array_fill(0, 7, []);
    foreach ($records as $r) {
        $service = $r['ServiceDay'] ?? [];
        $active = [];
        foreach (WEEKDAYS as $i => $name) {
            if (to_int($service[$name] ?? null) === 1 || ($service[$name] ?? null) === true) {
                $active[] = $i;
            }
        }
        foreach ($r['Headways'] ?? [] as $h) {
            $start = clock_seconds($h['StartTime'] ?? null);
            $end = clock_seconds($h['EndTime'] ?? null);
            $mins = array_filter([$h['MinHeadwayMins'] ?? null, $h['MaxHeadwayMins'] ?? null], fn($x) => is_numeric($x) && $x > 0);
            if ($start === null || $end === null || !$mins) {
                continue;
            }
            if ($end <= $start) {
                $end += 86400;  // 跨午夜
            }
            $headway = (int) round(array_sum($mins) / count($mins) * 60);
            foreach ($active as $d) {
                $days[$d]["$start|$end|$headway"] = [$start, $end, $headway];
            }
        }
    }
    $out = [];
    foreach ($days as $d => $bands) {
        if (!$bands) {
            continue;
        }
        $bands = array_values($bands);
        sort($bands);
        $norm = [];
        foreach ($bands as [$s, $e, $h]) {
            if ($norm && $s < $norm[count($norm) - 1][1]) {
                if ($e <= $norm[count($norm) - 1][1]) {
                    continue;
                }
                $s = $norm[count($norm) - 1][1];
            }
            $norm[] = [$s, $e, $h];
        }
        $out[$d] = $norm;
    }
    return $out;
}

/** 「06:02」→ 秒；凌晨 0～3 點算在前一天營運日的後面（加 24 小時） */
function metro_clock_s($text): ?int
{
    $s = clock_seconds($text);
    if ($s === null) {
        return null;
    }
    return $s < 3 * 3600 ? $s + 86400 : $s;
}

function runs_on($service, int $weekday): bool
{
    $v = ($service ?? [])[WEEKDAYS[$weekday]] ?? null;
    return in_array($v, [true, 1, '1', 'true', 'True'], true);
}

/**
 * TDX 車站時刻表 → 這條路線（這個方向）某一天的每一班車：[起站索引, 起站開車秒數, 終點索引]。
 * 沿著路線一站一站看：開往同一終點、時刻又對得上「上一站時刻 + 站間時間」的是同一班車；
 * 對不上的是從這站才開始的車（區間車、從機廠出來的第一班）。
 */
function metro_timetable_trips(array $p, array $entries, array &$used, int $weekday): array
{
    $idx = array_flip($p['stations']);
    $offsets = $p['offsets'];
    $atStation = [];
    foreach ($entries as $e) {
        $k = $idx[(string) ($e['StationID'] ?? '')] ?? null;
        $dest = $idx[(string) ($e['DestinationStationID'] ?? $e['DestinationStaionID'] ?? '')] ?? null;
        if ($k === null || $dest === null || $dest <= $k || !runs_on($e['ServiceDay'] ?? null, $weekday)) {
            continue;
        }
        foreach ($e['Timetables'] ?? [] as $t) {
            $sec = metro_clock_s($t['DepartureTime'] ?? $t['ArrivalTime'] ?? null);
            $key = "$k|$dest|$sec";
            if ($sec === null || isset($used[$key])) {
                continue;
            }
            $used[$key] = true;
            $atStation[$k][$dest][] = $sec;
        }
    }
    $trips = [];
    $moving = [];
    for ($k = 0; $k < count($p['stations']) - 1; $k++) {
        $deps = [];
        foreach ($atStation[$k] ?? [] as $dest => $secs) {
            sort($secs);
            $deps[$dest] = $secs;
        }
        $still = [];
        foreach ($moving as $trip) {  // 上一站開出的車：推算它到這站的時間，找最接近的那一筆
            [$k0, $t0, $dest] = $trip;
            if ($dest <= $k) {
                continue;
            }
            $still[] = $trip;
            if (empty($deps[$dest])) {
                continue;
            }
            $expect = $t0 - $offsets[$k0][1] + $offsets[$k][1];
            $best = null;
            foreach ($deps[$dest] as $m => $sec) {
                if ($best === null || abs($sec - $expect) < abs($deps[$dest][$best] - $expect)) {
                    $best = $m;
                }
                if ($sec > $expect + MATCH_S) {
                    break;
                }
            }
            if ($best !== null && abs($deps[$dest][$best] - $expect) <= MATCH_S) {
                array_splice($deps[$dest], $best, 1);
            }
        }
        foreach ($deps as $dest => $secs) {
            foreach ($secs as $sec) {
                $trip = [$k, $sec, $dest];
                $trips[] = $trip;
                $still[] = $trip;
            }
        }
        $moving = $still;
    }
    return $trips;
}

/** 算出每個星期幾、每條路線的每一班車（同樣班表的日子共用） */
function metro_all_trips(array &$model): void
{
    $timetable = $model['timetable'];
    if (!$timetable) {
        return;
    }
    $done = [];
    $order = array_keys($model['patterns']);
    usort($order, fn($a, $b) => count($model['patterns'][$b]['stations']) <=> count($model['patterns'][$a]['stations']));
    for ($d = 0; $d < 7; $d++) {
        $sig = md5(implode('', array_map(fn($e) => runs_on($e['ServiceDay'] ?? null, $d) ? '1' : '0', $timetable)));
        if (isset($done[$sig])) {
            foreach ($model['patterns'] as $k => $p) {
                $model['patterns'][$k]['trips'][$d] = $p['trips'][$done[$sig]] ?? [];
            }
            continue;
        }
        $used = [];
        foreach ($order as $k) {  // 長的路線先認領，區間車再給短的
            $model['patterns'][$k]['trips'][$d] = metro_timetable_trips($model['patterns'][$k], $timetable, $used, $d);
        }
        $done[$sig] = $d;
    }
}

/** 純計算：TDX 原始資料 → 推估用的路線模型 */
function metro_build_model(string $op, array $stationsRaw, array $s2s, array $frequency, array $linesRaw, array $shapesRaw, array $timetable = [], array $stationOfLine = []): array
{
    $warnings = [];
    $stations = [];
    foreach ($stationsRaw as $s) {
        $pos = $s['StationPosition'] ?? [];
        if (!empty($pos['PositionLon']) && !empty($pos['PositionLat'])) {
            $stations[(string) $s['StationID']] = ['name' => zh($s['StationName'] ?? null), 'lon' => (float) $pos['PositionLon'], 'lat' => (float) $pos['PositionLat']];
        }
    }
    $lineInfo = [];
    foreach ($linesRaw as $l) {
        $lineInfo[(string) ($l['LineID'] ?? $l['LineNo'] ?? '')] = $l;
    }
    $byRoute = $byLine = [];
    foreach ($frequency as $r) {
        $byRoute[(string) ($r['RouteID'] ?? '')][] = $r;
        $byLine[(string) ($r['LineID'] ?? $r['LineNo'] ?? '')][] = $r;
    }
    $shapeLines = [];
    foreach ($shapesRaw as $item) {
        foreach (parse_wkt_lines($item['Geometry'] ?? null) as $line) {
            $shapeLines[] = $line;
        }
    }
    $snapper = new TrackSnapper($shapeLines);
    $patterns = [];
    $raw = metro_patterns($s2s, $warnings);
    $fixed = array_values(array_filter(array_map(fn($p) => metro_fix_pattern($op, $p, $stations), $raw)));
    $fixed = metro_normalize_lines($fixed, $stationOfLine);  // LineID 對不上的先依車站歸到正確的線
    if ($stationOfLine) {  // 沒有站間時間的線（例如輕軌，或機捷只對到直達車）：用站序＋距離推估，一條線一條線補
        $have = array_flip(array_column($fixed, 'line'));
        $covered = [];  // 每條線已經有哪些車站（有站間時間的那幾段）
        foreach ($fixed as $fp0) {
            foreach ($fp0['stations'] as $sid) {
                $covered[$fp0['line']][$sid] = true;
            }
        }
        $added = [];
        foreach (metro_patterns_from_line_stations($stationOfLine, $stations) as $lp) {
            // 整條線都沒有、或這一段有兩站以上沒被涵蓋（例如分岔、普通車才停的站）：用站序補上，不要讓那段消失
            $missing = count(array_filter($lp['stations'], fn($sid) => !isset($covered[$lp['line']][$sid])));
            if ((!isset($have[$lp['line']]) || $missing >= 2) && ($fp = metro_fix_pattern($op, $lp, $stations))) {
                $fixed[] = $fp;
                $added[$lp['line']] = true;
            }
        }
        if ($added) {
            $warnings[] = implode('、', array_keys($added)) . ' 線沒有站間行駛時間，用距離推估';
        }
    }
    if (count($fixed) < count($raw)) {
        $warnings[] = (count($raw) - count($fixed)) . ' 條路線找不到車站座標，略過';
    }
    foreach ($fixed as $p) {
        $bands = metro_bands_by_day($byRoute[$p['route']] ?? $byLine[$p['line']] ?? []);
        $assumed = !$bands;
        if ($assumed) {
            $bands = array_fill(0, 7, metro_default_bands($op));
        }
        $offsets = metro_offsets($p);
        $info = $lineInfo[$p['line']] ?? [];
        $names = array_map(fn($sid) => $stations[$sid]['name'], $p['stations']);
        $coords = array_map(fn($sid) => [$stations[$sid]['lon'], $stations[$sid]['lat']], $p['stations']);
        for ($i = 0; $i < count($coords) - 1; $i++) {
            $snapper->length($coords[$i], $coords[$i + 1]);  // 先算好每一段對到哪條線（存檔後直接用）
        }
        $patterns[] = ['line' => $p['line'], 'route' => $p['route'], 'stations' => $p['stations'], 'names' => $names,
            'coords' => $coords, 'offsets' => $offsets, 'duration' => $offsets[count($offsets) - 1][0], 'bands' => $bands,
            'assumed_bands' => $assumed, 'headsign' => end($names), 'color' => line_color($op, $p['line'], $info),
            'line_name' => zh($info['LineName'] ?? null) ?: (LINE_NAMES["$op:{$p['line']}"] ?? $p['line']), 'trips' => []];
    }
    $model = ['op' => $op, 'name' => METRO_OPERATORS[$op] ?? $op, 'patterns' => $patterns, 'timetable' => $timetable,
        'snapper' => $snapper, 'warnings' => $warnings];
    metro_all_trips($model);
    unset($model['timetable']);  // 算完就不需要了，存檔小一點
    $model['has_timetable'] = (bool) $timetable;
    return $model;
}

const METRO_SOURCES = ['Station' => WEEK, 'S2STravelTime' => WEEK, 'Frequency' => WEEK, 'Shape' => MONTH, 'StationTimeTable' => WEEK, 'Line' => WEEK,
    'StationOfLine' => WEEK];

/** 向 TDX 抓資料、整理成路線模型（tools/build_metro.php 在背景呼叫） */
function metro_build(string $op): array
{
    $base = 'v2/Rail/Metro';
    $data = [];
    foreach (METRO_SOURCES as $endpoint => $ttl) {
        // 只有車站是一定要有的；輕軌沒有 S2S、班距等資料（TDX 回 400），就用推估
        $data[$endpoint] = $endpoint === 'Station' ? unwrap(tdx_cached("$base/$endpoint/$op", $ttl)) : tdx_optional("$base/$endpoint/$op", $ttl);
    }
    $data['Shape'] = metro_merge_shapes(metro_osm_shapes($op), $data['Shape']);  // 路線形狀優先用 OpenStreetMap，缺的線用 TDX 補
    return metro_build_model($op, $data['Station'], $data['S2STravelTime'], $data['Frequency'], $data['Line'], $data['Shape'],
        $data['StationTimeTable'], $data['StationOfLine']);
}

/** TDX 的原始資料都已經存檔了嗎（是的話在網頁請求裡直接整理，不用等背景） */
function metro_sources_cached(string $op): bool
{
    foreach (['Station'] as $endpoint) {
        if (cache_peek("tdx:v2/Rail/Metro/$endpoint/$op", 30 * DAY) === null) {
            return false;
        }
    }
    return true;
}

/** 路線模型：有存檔就用；沒有的話，資料都在就直接算，不然在背景下載並丟出 Loading（前端過幾秒再問） */
function metro_model(string $op): array
{
    $model = cache_peek("metro-model:$op", DAY);
    if ($model !== null) {
        return $model;
    }
    if (metro_sources_cached($op) || !empty($GLOBALS['METRO_BUILD_INLINE'])) {
        return cache_get("metro-model:$op", DAY, fn() => metro_build($op), ['error_ttl' => 300]);
    }
    metro_spawn_build($op);
    throw new Loading((METRO_OPERATORS[$op] ?? $op) . '的路線資料下載中');
}

/** 在背景開一個 PHP 程式下載、整理路線模型（5 分鐘內不重複開） */
function metro_spawn_build(string $op): void
{
    $flag = DATA_DIR . "/state/metro-build-$op";
    @mkdir(dirname($flag), 0777, true);
    if (is_file($flag) && time() - filemtime($flag) < 300) {
        return;
    }
    touch($flag);
    if (getenv('NO_SPAWN')) {  // 測試時不真的開背景程式
        return;
    }
    $script = dirname(__DIR__) . '/tools/build_metro.php';
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' ' . escapeshellarg($op) . ' > /dev/null 2>&1 &');
}

// ---------- 到站看板 ----------

/** TDX 到站看板 → 每一筆 = 某站、往某方向、下一班車還有幾秒到（時間都換成今天午夜起算的秒數） */
function metro_parse_board(array $rows, DateTimeImmutable $now): array
{
    $nowS = seconds_of_day($now);
    $out = [];
    foreach ($rows as $r) {
        if (!is_numeric($r['EstimateTime'] ?? null)) {
            continue;
        }
        $eta = (float) $r['EstimateTime'] * 60;  // TDX 以分鐘為單位
        if ($eta < 0 || $eta > 3600) {
            continue;
        }
        $at = $nowS;
        $stamp = $r['SrcUpdateTime'] ?? $r['UpdateTime'] ?? null;
        if ($stamp) {
            try {
                $seen = seconds_of_day((new DateTimeImmutable($stamp))->setTimezone(new DateTimeZone('Asia/Taipei')));
                if ($seen >= $nowS - 600 && $seen <= $nowS + 60) {
                    $at = $seen;
                }
            } catch (Exception $e) {
            }
        }
        $out[] = ['station' => (string) ($r['StationID'] ?? ''), 'dest' => (string) ($r['DestinationStationID'] ?? ''),
            'headsign' => zh($r['TripHeadSign'] ?? null) ?: zh($r['DestinationStationName'] ?? null),
            'line' => (string) ($r['LineID'] ?? $r['LineNO'] ?? $r['LineNo'] ?? ''), 'eta' => $eta, 'at' => $at];
    }
    return $out;
}

/** 看板資料：北捷有 API 帳號用北捷的（秒級）；其他系統讀 TDX 看板；都沒有回傳 null（改用時刻表） */
function metro_board(string $op, DateTimeImmutable $now, array $model): ?array
{
    if ($op === 'TRTC' && trtc_enabled()) {
        try {
            $rows = trtc_board($model, $now);
            if ($rows) {
                return $rows;
            }
        } catch (AppError $e) {
            // 改用 TDX 看板或時刻表
        }
    }
    if (!in_array($op, METRO_LIVE_OPERATORS, true)) {
        return null;
    }
    try {
        $raw = tdx_cached("v2/Rail/Metro/LiveBoard/$op", tdx_ttl(60, 120), ['error_ttl' => 120, 'max_stale' => 300]);
    } catch (AppError $e) {
        return null;
    }
    return metro_parse_board(unwrap($raw), $now);
}

// ---------- 推估（純計算） ----------

/** 依班距，列出「現在還在路上」的班次：[[從起點發車的秒數, 班距], ...] */
function metro_scheduled_departures(array $p, float $nowS, int $weekday): array
{
    $out = [];
    $span = $p['duration'];
    foreach ([[0, $weekday], [-86400, ($weekday + 6) % 7]] as [$shift, $day]) {  // 凌晨還在跑的車屬於前一天
        foreach ($p['bands'][$day] ?? [] as [$start, $end, $headway]) {
            $start += $shift;
            $end += $shift;
            $lo = max($start, $nowS - $span);
            $hi = min($end - 1e-6, $nowS);
            if ($hi < $lo) {
                continue;
            }
            for ($t = $start + ceil(($lo - $start) / $headway) * $headway; $t <= $hi; $t += $headway) {
                $out[] = [$t, $headway];
            }
        }
    }
    return $out;
}

/** 有逐班時刻表時：[[換算成從路線起點發車的秒數, 起站索引, 終點索引], ...]；沒有時刻表回傳 null */
function metro_timetable_runs(array $p, int $weekday): ?array
{
    $trips = $p['trips'] ?? [];
    if (!$trips || !array_filter($trips)) {
        return null;
    }
    $out = [];
    foreach ([[0, $weekday], [-86400, ($weekday + 6) % 7]] as [$shift, $day]) {
        foreach ($trips[$day] ?? [] as [$k0, $dep, $end]) {
            $out[] = [$dep + $shift - $p['offsets'][$k0][1], $k0, $end];
        }
    }
    return $out;
}

/** 發車後經過 elapsed 秒，列車在哪：[起站索引, 迄站索引, 比例]；不在路上回傳 null */
function metro_locate(array $offsets, float $elapsed): ?array
{
    $n = count($offsets);
    if ($elapsed < 0 || $elapsed > $offsets[$n - 1][0]) {
        return null;
    }
    foreach ($offsets as $i => [$arr, $dep]) {
        if ($arr <= $elapsed && $elapsed <= $dep) {
            return [$i, $i, 0.0];
        }
        if ($i + 1 < $n && $dep < $elapsed && $elapsed < $offsets[$i + 1][0]) {
            $next = $offsets[$i + 1][0];
            return [$i, $i + 1, ($elapsed - $dep) / ($next - $dep)];
        }
    }
    return [$n - 1, $n - 1, 0.0];
}

/** 看板上的一筆屬於哪一條路線、哪個方向（目的地在這一站之後的路線才算同方向） */
function metro_pick_pattern(array $patterns, array $row): ?int
{
    $best = null;
    $bestScore = null;
    foreach ($patterns as $k => $p) {
        if ($row['line'] && $p['line'] && $row['line'] !== $p['line']) {
            continue;
        }
        $i = array_search($row['station'], $p['stations'], true);
        if ($i === false) {
            continue;
        }
        $later = array_slice($p['stations'], $i + 1);
        if ($row['dest']) {
            $arrivingTerminal = $row['dest'] === $row['station'] && $i === count($p['stations']) - 1;
            if (!in_array($row['dest'], $later, true) && !$arrivingTerminal) {
                continue;
            }
            $endsHere = end($p['stations']) === $row['dest'];
        } else {
            $names = array_slice($p['names'], $i + 1);
            $hit = false;
            foreach ($names as $n) {
                if ($n && $row['headsign'] && str_contains($row['headsign'], $n)) {
                    $hit = true;
                    break;
                }
            }
            if (!$hit) {
                continue;
            }
            $endsHere = str_contains($row['headsign'], $p['headsign']);
        }
        $score = [$endsHere ? 1 : 0, count($p['stations'])];  // 終點相同優先，其次選較長的主線
        if ($bestScore === null || $score > $bestScore) {
            $best = $k;
            $bestScore = $score;
        }
    }
    return $best;
}

function metro_current_headway(array $p, float $nowS, int $weekday): ?float
{
    foreach ($p['bands'][$weekday] ?? [] as [$s, $e, $h]) {
        if ($s <= $nowS && $nowS < $e) {
            return (float) $h;
        }
    }
    foreach ($p['bands'][($weekday + 6) % 7] ?? [] as [$s, $e, $h]) {
        if ($s <= $nowS + 86400 && $nowS + 86400 < $e) {
            return (float) $h;
        }
    }
    return null;
}

/** 由看板反推每條路線上列車的發車時間：[路線索引 => [發車秒數, ...]] */
function metro_live_departures(array $patterns, array $board, float $nowS, int $weekday = 0): array
{
    $implied = [];
    foreach ($board as $row) {
        $k = metro_pick_pattern($patterns, $row);
        if ($k === null) {
            continue;
        }
        $p = $patterns[$k];
        $i = array_search($row['station'], $p['stations'], true);
        $t0 = $row['at'] + $row['eta'] - $p['offsets'][$i][0];
        if ($t0 > $nowS || $nowS - $t0 > $p['duration'] + 60) {
            continue;  // 還沒從起點出發，或早就到終點了
        }
        $implied[$k][] = $t0;
    }
    $result = [];
    foreach ($implied as $k => $values) {
        $headway = metro_current_headway($patterns[$k], $nowS, $weekday);
        $gap = $headway ? min(CLUSTER_SECONDS, $headway / 2) : CLUSTER_SECONDS;
        sort($values);
        $groups = [[$values[0]]];
        foreach (array_slice($values, 1) as $v) {
            $last = &$groups[count($groups) - 1];
            if ($v - $last[count($last) - 1] <= $gap) {
                $last[] = $v;
            } else {
                $groups[] = [$v];
            }
            unset($last);
        }
        $result[$k] = array_map('median', $groups);
    }
    return $result;
}

/** 算出某個系統目前所有列車的位置：[['k' => 路線索引, 'i', 'j', 'frac', 'source'], ...] */
function metro_estimate_trains(array $model, ?array $board, DateTimeImmutable $now): array
{
    $nowS = seconds_of_day($now);
    $weekday = weekday($now);
    $patterns = $model['patterns'];
    $live = $board ? metro_live_departures($patterns, $board, $nowS, $weekday) : [];
    $linesOnBoard = [];
    foreach (array_keys($live) as $k) {
        $linesOnBoard[$patterns[$k]['line']] = true;
    }
    // 看板列出「每一站」下一班車時，每一台在跑的車都會出現在看板上，可以完全由看板推回來
    $fullBoard = in_array($model['op'], METRO_FULL_BOARD, true) || array_filter($board ?? [], fn($r) => !empty($r['full']));
    $trains = [];
    foreach ($patterns as $k => $p) {
        $runs = array_map(fn($t0) => [$t0, 'live'], $live[$k] ?? []);
        $trips = metro_timetable_runs($p, $weekday);
        if ($trips !== null && $fullBoard && isset($linesOnBoard[$p['line']])) {
            $trips = [];  // 這條線看板很完整：只畫看板上的車
        }
        if ($trips !== null) {  // 有逐班時刻表：每一班照時刻表放，看板有校正到的那班用看板的
            foreach ($trips as [$t0, $start, $end]) {
                $near = false;
                foreach ($runs as [$t]) {
                    if (abs($t0 - $t) <= 90) {
                        $near = true;
                        break;
                    }
                }
                if ($near) {
                    continue;
                }
                $spot = metro_locate($p['offsets'], $nowS - $t0);
                if ($spot && $spot[0] >= $start && $spot[0] < $end) {  // 區間車只在它自己的起訖站之間
                    $trains[] = ['k' => $k, 'i' => $spot[0], 'j' => $spot[1], 'frac' => $spot[2], 'source' => 'timetable'];
                }
            }
            foreach ($runs as [$t0]) {
                $spot = metro_locate($p['offsets'], $nowS - $t0);
                if ($spot) {
                    $trains[] = ['k' => $k, 'i' => $spot[0], 'j' => $spot[1], 'frac' => $spot[2], 'source' => 'live'];
                }
            }
            continue;
        }
        if (!($fullBoard && isset($linesOnBoard[$p['line']]))) {  // 看板不完整：用班距補上
            foreach (metro_scheduled_departures($p, $nowS, $weekday) as [$t0, $headway]) {
                $near = false;
                foreach ($runs as [$t]) {
                    if (abs($t0 - $t) <= $headway / 2) {
                        $near = true;
                        break;
                    }
                }
                if (!$near) {
                    $runs[] = [$t0, 'schedule'];
                }
            }
        }
        foreach ($runs as [$t0, $source]) {
            $spot = metro_locate($p['offsets'], $nowS - $t0);
            if ($spot) {
                $trains[] = ['k' => $k, 'i' => $spot[0], 'j' => $spot[1], 'frac' => $spot[2], 'source' => $source];
            }
        }
    }
    return $trains;
}

function metro_to_features(array $model, array $trains): array
{
    $features = [];
    $snapper = $model['snapper'];
    foreach ($trains as $t) {
        $p = $model['patterns'][$t['k']];
        $i = $t['i'];
        $j = $t['j'];
        $coords = $p['coords'];
        $atStation = $i === $j;
        $frac = $t['frac'];
        $speed = 0.0;
        if (!$atStation) {  // 出站加速、進站減速
            $run = $p['offsets'][$j][0] - $p['offsets'][$i][1];
            $length = $snapper->length($coords[$i], $coords[$j]);
            $speed = motion_speed($frac, $length, $run, ACCEL['metro']);
            $frac = motion_distance($frac, $length, $run, ACCEL['metro']);
        }
        [$lon, $lat] = $snapper->position($coords[$i], $coords[$j], $frac);
        if ($atStation) {
            [$a, $b, $f] = $i + 1 < count($coords) ? [$i, $i + 1, 0.02] : [$i - 1, $i, 0.98];
            $heading = $a >= 0 ? $snapper->heading($coords[$a], $coords[$b], $f) : null;
        } else {
            $heading = $snapper->heading($coords[$i], $coords[$j], $frac);
        }
        $features[] = point_feature($lon, $lat, [
            'system' => 'metro', 'bearing' => $heading, 'operator' => $model['op'], 'operator_name' => $model['name'],
            'line' => $p['line'], 'line_name' => $p['line_name'], 'color' => $p['color'], 'headsign' => $p['headsign'],
            'state' => $atStation ? 'at' : 'run', 'at' => $atStation ? $p['names'][$i] : null,
            'prev' => $atStation ? null : $p['names'][$i], 'next' => $atStation ? null : $p['names'][$j],
            'next_after' => $p['names'][$j + ($atStation ? 1 : 0)] ?? null,
            'source' => $t['source'], 'assumed' => $p['assumed_bands'],
            'speed' => $speed !== null ? (int) round($speed) : null]);
    }
    return $features;
}

/** api/metro.php：各捷運、輕軌系統目前的列車推估位置 */
function metro_positions(array $ops): array
{
    return cache_get('metro-positions:' . implode(',', $ops), 10, function () use ($ops) {
        $now = now_taipei();
        $features = [];
        $summary = [];
        $warnings = [];
        $loading = [];
        foreach ($ops as $op) {
            $name = METRO_OPERATORS[$op];
            try {
                $model = metro_model($op);
            } catch (Loading $e) {
                $loading[] = $name;
                continue;
            } catch (AppError $e) {
                $warnings[] = "{$name}：" . $e->getMessage();
                continue;
            }
            $board = metro_board($op, $now, $model);
            $trains = metro_estimate_trains($model, $board, $now);
            $features = array_merge($features, metro_to_features($model, $trains));
            $count = fn($src) => count(array_filter($trains, fn($t) => $t['source'] === $src));
            $summary[$op] = ['name' => $name, 'live' => $count('live'), 'timetable' => $count('timetable'), 'schedule' => $count('schedule'),
                'board' => $board !== null, 'board_source' => $board ? (($board[0]['source'] ?? '') === 'trtc' ? 'trtc' : 'tdx') : null];
            foreach ($model['warnings'] as $w) {
                $warnings[] = "$name $w";
            }
        }
        if (!$summary && $loading) {
            throw new Loading(implode('、', $loading) . '的路線資料下載中');
        }
        if (!$features && !$summary) {
            throw new AppError($warnings[0] ?? '沒有取得任何捷運資料', 502);
        }
        return collection($features, ['systems' => $summary, 'warnings' => $warnings, 'loading' => $loading,
            'generated' => iso_time($now)]);
    }, ['error_ttl' => 5, 'max_stale' => 30]);
}

/** 後台「資料下載」顯示的一句話：幾條路線、幾班車 */
function metro_model_summary(array $model): string
{
    $trips = 0;
    $lines = [];  // 線的代號 => [不同路段的站數]（看得出哪條線缺了一段、有沒有分岔）
    foreach ($model['patterns'] as $p) {
        $trips += count($p['trips'][2] ?? []);  // 星期三
        $id = (string) ($p['line'] ?? '');
        if ($id === '') {
            continue;
        }
        $set = $p['stations'] ?? [];
        sort($set);
        $lines[$id][implode('|', $set)] = count($set);
    }
    $list = implode('、', array_map(function ($id, $sets) {
        $n = array_values(array_filter($sets));
        rsort($n);
        return $n ? "{$id} " . implode('/', $n) . ' 站' : $id;
    }, array_keys($lines), $lines));
    return ($lines ? count($lines) . " 條線（{$list}）、" : '') . count($model['patterns']) . ' 條路線（含方向）'
        . ($model['has_timetable'] ? "、平日 {$trips} 班車" : '、沒有逐班時刻表，用班距');
}
