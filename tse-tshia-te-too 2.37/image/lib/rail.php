<?php
// 臺鐵、高鐵列車位置推算，以及鐵路、捷運路線圖。
//
// TDX 沒有鐵路列車的 GPS，做法是：
//   1. 讀今天的時刻表，知道每班車預定幾點到、離每一站。
//   2. 臺鐵另外讀「列車即時動態」，知道列車現在在哪一站、誤點幾分鐘（高鐵沒有）。
//   3. 用現在時間算出列車在哪兩站之間、走了幾成，再沿著鐵路線型換成座標（出站加速、進站減速）。

const RAIL_SYSTEMS = [
    'tra' => ['name' => '臺鐵', 'stations' => ['v3/Rail/TRA/Station', 'Stations'],
        'timetable' => ['v3/Rail/TRA/DailyTrainTimetable/Today', 'TrainTimetables'],
        'shape' => ['v3/Rail/TRA/Shape', 'Shapes'], 'live' => ['v3/Rail/TRA/TrainLiveBoard', 'TrainLiveBoards']],
    'thsr' => ['name' => '高鐵', 'stations' => ['v2/Rail/THSR/Station', null],
        'timetable' => ['v2/Rail/THSR/DailyTimetable/Today', null], 'shape' => ['v2/Rail/THSR/Shape', null], 'live' => null],
];

/** '06:15' → 從午夜起算的分鐘數 */
function rail_minutes($text): ?float
{
    $s = clock_seconds($text);
    return $s === null ? null : $s / 60;
}

function rail_parse_stations($raw, string $system): array
{
    $out = [];
    foreach (unwrap($raw, RAIL_SYSTEMS[$system]['stations'][1]) as $s) {
        $pos = $s['StationPosition'] ?? [];
        if (!empty($pos['PositionLon']) && !empty($pos['PositionLat'])) {
            $out[(string) $s['StationID']] = ['name' => zh($s['StationName'] ?? null), 'lon' => (float) $pos['PositionLon'], 'lat' => (float) $pos['PositionLat']];
        }
    }
    return $out;
}

function rail_parse_shape($raw, string $system): array
{
    $lines = [];
    foreach (unwrap($raw, RAIL_SYSTEMS[$system]['shape'][1]) as $item) {
        foreach (parse_wkt_lines($item['Geometry'] ?? null) as $line) {
            $lines[] = $line;
        }
    }
    return $lines;
}

/** 每日時刻表 → [['no','type','from','to','stops' => [['id','name','arr','dep'], ...]], ...]（時間單位：分鐘） */
function rail_parse_timetable($raw, string $system): array
{
    $trains = [];
    foreach (unwrap($raw, RAIL_SYSTEMS[$system]['timetable'][1]) as $item) {
        $info = $item['TrainInfo'] ?? $item['DailyTrainInfo'] ?? [];
        $raw_stops = $item['StopTimes'] ?? [];
        usort($raw_stops, fn($a, $b) => to_int($a['StopSequence'] ?? 0, 0) <=> to_int($b['StopSequence'] ?? 0, 0));
        $stops = [];
        $offset = 0.0;
        $prev = null;
        foreach ($raw_stops as $s) {
            $arr = rail_minutes($s['ArrivalTime'] ?? $s['DepartureTime'] ?? null);
            $dep = rail_minutes($s['DepartureTime'] ?? $s['ArrivalTime'] ?? null);
            if ($arr === null || $dep === null) {
                continue;
            }
            $arr += $offset;
            if ($prev !== null && $arr < $prev - 600) {  // 跨過午夜
                $offset += 1440;
                $arr += 1440;
            }
            $dep += $offset;
            if ($dep < $arr - 600) {
                $offset += 1440;
                $dep += 1440;
            }
            $stops[] = ['id' => (string) $s['StationID'], 'name' => zh($s['StationName'] ?? null), 'arr' => $arr, 'dep' => $dep];
            $prev = $dep;
        }
        if (count($stops) >= 2) {
            $tl = to_int($info['TripLine'] ?? null);
            $trains[] = ['no' => trim((string) ($info['TrainNo'] ?? '')),
                'type' => zh($info['TrainTypeName'] ?? null) ?: RAIL_SYSTEMS[$system]['name'],
                'via' => [1 => '山線', 2 => '海線', 3 => '成追線'][$tl] ?? null,
                'from' => zh($info['StartingStationName'] ?? null) ?: $stops[0]['name'],
                'to' => zh($info['EndingStationName'] ?? null) ?: end($stops)['name'], 'stops' => $stops];
        }
    }
    return $trains;
}

/** 車種的短名稱：「自強(推拉式自強號且無自行車車廂)」→「自強」；EMU3000 →「新自強」 */
function rail_short_type(string $type, string $system): string
{
    if ($system === 'thsr') {
        return '高鐵';
    }
    foreach ([['/3000/u', '新自強'], ['/普悠瑪/u', '普悠瑪'], ['/太魯閣/u', '太魯閣'], ['/自強/u', '自強'], ['/莒光/u', '莒光'], ['/區間快/u', '區間快'],
        ['/區間/u', '區間'], ['/復興/u', '復興'], ['/普快|普通/u', '普快'], ['/觀光|郵輪|鳴日|藍皮/u', '觀光列車']] as [$re, $name]) {
        if (preg_match($re, $type)) {
            return $name;
        }
    }
    return $type !== '' ? mb_substr($type, 0, 6) : '臺鐵';
}

/**
 * 今天的「鐵路模型」：車站、時刻表、沿著鐵路的線型（每一對相鄰停靠站已經先對好線，存檔後直接用）。
 * 一天整理一次。
 */
function rail_model(string $system): array
{
    $today = now_taipei()->format('Y-m-d');
    return cache_get("rail-model:$system:$today", DAY, function () use ($system, $today) {
        $sys = RAIL_SYSTEMS[$system];
        $stations = rail_parse_stations(tdx_cached($sys['stations'][0], WEEK), $system);
        $trains = rail_parse_timetable(tdx_cached($sys['timetable'][0], DAY, ['key' => $sys['timetable'][0] . "@$today"]), $system);
        try {
            $lines = rail_parse_shape(tdx_cached($sys['shape'][0], MONTH, ['error_ttl' => 1800]), $system);
        } catch (AppError $e) {
            $lines = [];  // 線型抓不到就用直線
        }
        $snapper = new TrackSnapper($lines);
        $done = [];
        foreach ($trains as $t) {
            for ($k = 0; $k + 1 < count($t['stops']); $k++) {
                $key = $t['stops'][$k]['id'] . '>' . $t['stops'][$k + 1]['id'];
                $a = $stations[$t['stops'][$k]['id']] ?? null;
                $b = $stations[$t['stops'][$k + 1]['id']] ?? null;
                if ($a && $b && !isset($done[$key])) {
                    $done[$key] = true;
                    $snapper->length([$a['lon'], $a['lat']], [$b['lon'], $b['lat']]);
                }
            }
        }
        return ['system' => $system, 'stations' => $stations, 'trains' => $trains, 'snapper' => $snapper];
    }, ['error_ttl' => 120]);
}

/** 臺鐵列車即時動態：[車次 => ['station', 'status'(0 進站中、1 在站上、2 已離站), 'delay'(分), 'time']] */
function rail_live(string $system): array
{
    $source = RAIL_SYSTEMS[$system]['live'];
    if (!$source) {
        return [];
    }
    try {
        return cache_get("rail-live:$system", tdx_ttl(60, 90), function () use ($source) {
            $out = [];
            foreach (unwrap(tdx_get($source[0]), $source[1]) as $r) {
                $no = trim((string) ($r['TrainNo'] ?? ''));
                if ($no !== '') {
                    $out[$no] = ['station' => (string) ($r['StationID'] ?? ''), 'status' => to_int($r['TrainStationStatus'] ?? null, -1),
                        'delay' => (float) ($r['DelayTime'] ?? 0), 'time' => $r['SrcUpdateTime'] ?? $r['UpdateTime'] ?? null];
                }
            }
            return $out;
        }, ['error_ttl' => 60, 'max_stale' => 300]);
    } catch (AppError $e) {
        return [];  // 即時動態失敗時只用時刻表推算
    }
}

/**
 * 這筆即時動態能不能用在「今天這班車」：可以回傳原本的紀錄，不行回傳 null。
 *   1. 紀錄本身的時間（SrcUpdateTime）超過 30 分鐘沒更新 → 舊資料（例如前一晚留下來的最後位置）
 *   2. 紀錄的車站不在這班車的停靠站上 → 回送或改點，不是這班載客的車
 *   3. 照這筆紀錄算出來的「誤點」要合理：早到最多 10 分、和 TDX 給的誤點差不超過 30 分
 * 跨午夜的班次：$nowMin 已經用營運日換算（rail_now_min），這裡再容許前後一天的差。
 */
function rail_live_check(array $stops, float $nowMin, ?array $live, ?DateTimeImmutable $now = null): ?array
{
    if (!$live || ($live['station'] ?? '') === '') {
        return null;
    }
    if (!empty($live['time'])) {
        try {
            $age = (($now ?? now_taipei())->getTimestamp() - (new DateTimeImmutable($live['time']))->getTimestamp()) / 60;
            if ($age > 30) {
                return null;
            }
        } catch (Exception $e) {
        }
    }
    foreach ($stops as $s) {
        if ($s['id'] === $live['station']) {
            $sched = ($live['status'] ?? -1) === 2 ? $s['dep'] : $s['arr'];
            $late = $nowMin - $sched;
            foreach ([$late + 1440, $late - 1440] as $alt) {  // 跨午夜：取最接近的
                if (abs($alt) < abs($late)) {
                    $late = $alt;
                }
            }
            $reported = (float) ($live['delay'] ?? 0);
            return $late >= -10 && abs($late - $reported) <= 30 ? $live : null;
        }
    }
    return null;
}

/**
 * 推算列車位置：回傳 [起站索引, 迄站索引, 兩站間已走比例, 狀態 at/run, 來源 live/schedule]；不在路上回傳 null。
 * 誤點 5 分鐘 = 拿 5 分鐘前的時間去對時刻表。
 */
function rail_estimate(array $stops, float $nowMin, float $delay = 0.0, ?array $live = null): ?array
{
    $n = count($stops);
    if ($n < 2) {
        return null;
    }
    $t = $nowMin - $delay;
    $fraction = function (int $i, int $j) use ($stops, $t) {
        $start = $stops[$i]['dep'];
        $end = $stops[$j]['arr'];
        return $end <= $start ? 0.5 : ($t - $start) / ($end - $start);
    };
    if ($live) {
        $idx = null;
        foreach ($stops as $k => $s) {
            if ($s['id'] === $live['station']) {
                $idx = $k;
                break;
            }
        }
        if ($idx !== null && !rail_live_check($stops, $nowMin, $live)) {
            $idx = null;  // 不可信的即時紀錄（舊的、回送、前一天的）：改用時刻表
        }
        if ($idx !== null) {
            $status = $live['status'];
            if ($status === 1 || ($status === 0 && $idx === 0)) {
                return [$idx, $idx, 0.0, 'at', 'live'];
            }
            if ($status === 0) {  // 進站中：在前一站和這一站之間，靠近這一站
                return [$idx - 1, $idx, min(max($fraction($idx - 1, $idx), 0.85), 0.98), 'run', 'live'];
            }
            if ($status === 2) {
                if ($idx === $n - 1) {
                    return null;  // 已抵達終點
                }
                return [$idx, $idx + 1, min(max($fraction($idx, $idx + 1), 0.03), 0.95), 'run', 'live'];
            }
        }
    }
    if ($t < $stops[0]['dep'] - 1 || $t > $stops[$n - 1]['arr'] + 1) {
        return null;
    }
    foreach ($stops as $i => $s) {
        if (($s['arr'] <= $t && $t <= $s['dep']) || ($i === 0 && $t <= $s['dep']) || ($i === $n - 1 && $t >= $s['arr'])) {
            return [$i, $i, 0.0, 'at', 'schedule'];
        }
        if ($i < $n - 1 && $s['dep'] < $t && $t < $stops[$i + 1]['arr']) {
            return [$i, $i + 1, $fraction($i, $i + 1), 'run', 'schedule'];
        }
    }
    return null;
}

/** 列車往哪個方向開：停在站上就看出站方向（終點站看進站方向） */
function rail_heading(array $stops, int $i, int $j, array $stations, TrackSnapper $snapper): ?int
{
    $atEnd = false;
    if ($i === $j) {
        [$i, $j, $atEnd] = $i + 1 < count($stops) ? [$i, $i + 1, false] : [$i - 1, $i, true];
    }
    if ($i < 0) {
        return null;
    }
    $a = $stations[$stops[$i]['id']] ?? null;
    $b = $stations[$stops[$j]['id']] ?? null;
    if (!$a || !$b) {
        return null;
    }
    return $snapper->heading([$a['lon'], $a['lat']], [$b['lon'], $b['lat']], $atEnd ? 0.98 : 0.02);
}

/** 現在是第幾分鐘（跨午夜的車：時刻表從前一天開始算，凌晨要加 24 小時） */
function rail_now_min(DateTimeImmutable $now, ?array $train = null): float
{
    $m = seconds_of_day($now) / 60;
    if ($train && $m < 240 && $train['stops'][0]['dep'] > 1200) {
        $m += 1440;
    }
    return $m;
}

function rail_features(string $system, array $model, array $live, DateTimeImmutable $now): array
{
    $stations = $model['stations'];
    $snapper = $model['snapper'];
    $features = [];
    foreach ($model['trains'] as $train) {
        $stops = $train['stops'];
        $nowMin = rail_now_min($now, $train);
        $info = rail_live_check($stops, $nowMin, $live[$train['no']] ?? null, $now);
        $delay = $info ? $info['delay'] : 0.0;
        $result = rail_estimate($stops, $nowMin, $delay, $info);
        if ($result === null) {
            continue;
        }
        [$i, $j, $frac, $state, $source] = $result;
        $a = $stations[$stops[$i]['id']] ?? null;
        $b = $stations[$stops[$j]['id']] ?? null;
        if (!$a || !$b) {
            continue;
        }
        $pa = [$a['lon'], $a['lat']];
        $pb = [$b['lon'], $b['lat']];
        $speed = 0.0;
        if ($state === 'run') {  // 出站加速、進站減速；時速也從同一條曲線算
            $run = max(60.0, ($stops[$j]['arr'] - $stops[$i]['dep']) * 60);
            $length = $snapper->length($pa, $pb);
            $speed = motion_speed($frac, $length, $run, ACCEL[$system]);
            $frac = motion_distance($frac, $length, $run, ACCEL[$system]);
        }
        [$lon, $lat] = $snapper->position($pa, $pb, $frac);
        $features[] = point_feature($lon, $lat, [
            'system' => $system,
            'bearing' => $state === 'run' ? $snapper->heading($pa, $pb, $frac) : rail_heading($stops, $i, $j, $stations, $snapper),
            'no' => $train['no'], 'type' => $train['type'], 'from' => $train['from'], 'to' => $train['to'], 'state' => $state,
            'at' => $state === 'at' ? $stops[$i]['name'] : null, 'prev' => $state === 'run' ? $stops[$i]['name'] : null,
            'next' => $state === 'run' ? $stops[$j]['name'] : ($stops[$i + 1]['name'] ?? null),
            'delay' => $info ? (int) round($delay) : null, 'source' => $source,
            'speed' => $speed !== null ? (int) round($speed) : null]);
    }
    return $features;
}

/** api/rail.php：目前所有列車的推算位置 */
function rail_positions(string $system): array
{
    tdx_require();
    return cache_get("rail-positions:$system", 10, function () use ($system) {
        $now = now_taipei();
        return collection(rail_features($system, rail_model($system), rail_live($system), $now), ['generated' => iso_time($now)]);
    }, ['error_ttl' => 10, 'max_stale' => 60]);
}

function rail_clock(?float $minutes): ?string
{
    if ($minutes === null) {
        return null;
    }
    $m = ((int) round($minutes)) % 1440;
    return sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
}

/** 一班車的停靠站和路線：開過的（passed）和接下來要走的（ahead）分開，地圖上分兩種顏色畫 */
function rail_train_run(string $system, array $train, array $model, ?array $info, float $nowMin): array
{
    $stations = $model['stations'];
    $snapper = $model['snapper'];
    $stops = $train['stops'];
    $info = rail_live_check($stops, $nowMin, $info);  // 前一天、回送的紀錄不算這班車的誤點
    $delay = $info ? $info['delay'] : 0.0;
    $result = rail_estimate($stops, $nowMin, $delay, $info);
    $coord = array_map(fn($s) => isset($stations[$s['id']]) ? [$stations[$s['id']]['lon'], $stations[$s['id']]['lat']] : null, $stops);
    if ($result === null) {  // 還沒發車或已經到終點
        $i = $j = ($nowMin - $delay < $stops[0]['dep']) ? 0 : count($stops) - 1;
        $frac = 0.0;
        $state = 'at';
    } else {
        [$i, $j, $frac, $state] = $result;
    }
    $speed = $state === 'run' ? null : 0;
    $timeFrac = $frac;
    if ($state === 'run' && $coord[$i] && $coord[$j]) {
        $run = max(60.0, ($stops[$j]['arr'] - $stops[$i]['dep']) * 60);
        $len = $snapper->length($coord[$i], $coord[$j]);
        $speed = motion_speed($timeFrac, $len, $run, ACCEL[$system]);
        $frac = motion_distance($timeFrac, $len, $run, ACCEL[$system]);
    }
    $passed = $ahead = [];
    for ($k = 0; $k + 1 < count($stops); $k++) {
        $a = $coord[$k];
        $b = $coord[$k + 1];
        if (!$a || !$b) {
            continue;
        }
        if ($k < $i) {
            $passed = array_merge($passed, $snapper->path($a, $b));
        } elseif ($k === $i && $j === $i + 1) {
            $passed = array_merge($passed, $snapper->path($a, $b, 0.0, $frac));
            $ahead = array_merge($ahead, $snapper->path($a, $b, $frac, 1.0));
        } else {
            $ahead = array_merge($ahead, $snapper->path($a, $b));
        }
    }
    $rnd = fn($line) => array_map(fn($p) => [round($p[0], 5), round($p[1], 5)], $line);
    $outStops = [];
    $pos = null;  // 列車在停靠站列表裡的位置（例如 3.4 = 第 3 站和第 4 站之間，走了四成）
    foreach ($stops as $k => $s) {
        if (!$coord[$k]) {
            continue;
        }
        if ($k === $i) {
            $pos = count($outStops) + ($state === 'run' ? $frac : 0);
        }
        $gone = $k < $i || ($k === $i && $state === 'run');
        $outStops[] = ['id' => $s['id'], 'name' => $s['name'], 'lon' => round($coord[$k][0], 5), 'lat' => round($coord[$k][1], 5),
            'arr' => rail_clock($s['arr']), 'dep' => rail_clock($s['dep']),
            'est' => ($gone || !$delay) ? null : rail_clock(($k ? $s['arr'] : $s['dep']) + $delay),  // 還沒到的站：時刻表 + 誤點
            'passed' => $gone, 'here' => $k === $i && $state === 'at'];
    }
    // 還沒發車、行駛中、已經到終點（還沒發車、到終點時不畫列車，也不寫「準點」）
    $phase = $result !== null ? 'running' : ($nowMin - $delay < $stops[0]['dep'] ? 'before' : 'after');
    return ['system' => $system, 'no' => $train['no'], 'type' => $train['type'], 'from' => $train['from'], 'to' => $train['to'],
        'delay' => $info && $result !== null ? (int) round($delay) : null, 'state' => $state, 'phase' => $phase, 'stops' => $outStops,
        'pos' => $result === null ? null : ($pos === null ? null : round($pos, 3)), 'speed' => $speed === null ? null : (int) round($speed),
        'passed' => $rnd($passed), 'ahead' => $rnd($ahead)];
}

/** api/train.php：點地圖上的臺鐵、高鐵列車，畫出它的路線和停靠站 */
function rail_train(string $system, string $no): array
{
    tdx_require();
    $model = rail_model($system);
    $found = null;
    foreach ($model['trains'] as $t) {
        if ($t['no'] === $no) {
            $found = $t;
            break;
        }
    }
    if (!$found) {
        throw new AppError("今天的時刻表裡沒有 $no 次", 404);
    }
    $live = rail_live($system);
    return rail_train_run($system, $found, $model, $live[$no] ?? null, rail_now_min(now_taipei(), $found));
}

/** api/lines.php：臺鐵、高鐵路線，加上這個縣市附近的捷運、輕軌路線（地圖底下的線） */
function rail_network(array $ops): array
{
    tdx_require();
    $key = 'network:' . implode(',', $ops);
    return cache_get($key, DAY, function () use ($ops) {
        $features = [];
        $warnings = [];
        foreach (['tra', 'thsr'] as $system) {
            try {
                foreach (rail_parse_shape(tdx_cached(RAIL_SYSTEMS[$system]['shape'][0], MONTH), $system) as $pts) {
                    $features[] = line_feature($pts, ['kind' => 'line', 'system' => $system, 'name' => RAIL_SYSTEMS[$system]['name']]);
                }
            } catch (AppError $e) {
                $warnings[] = RAIL_SYSTEMS[$system]['name'] . '路線：' . $e->getMessage();
            }
        }
        foreach ($ops as $op) {
            try {
                foreach (metro_shapes($op) as $item) {
                    $line = (string) ($item['LineID'] ?? $item['LineNo'] ?? '');
                    foreach (parse_wkt_lines($item['Geometry'] ?? null) as $pts) {
                        $features[] = line_feature($pts, ['kind' => 'line', 'system' => 'metro', 'operator' => $op, 'line' => $line,
                            'name' => trim((METRO_OPERATORS[$op] ?? $op) . ' ' . zh($item['LineName'] ?? null)), 'color' => line_color($op, $line)]);
                    }
                }
            } catch (AppError $e) {
                $warnings[] = (METRO_OPERATORS[$op] ?? $op) . '路線：' . $e->getMessage();
            }
        }
        if (!$features) {
            throw new AppError($warnings[0] ?? '沒有取得任何路線資料', 502);
        }
        return collection($features, ['warnings' => $warnings]);
    }, ['error_ttl' => 120]);
}
