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
function bus_sheet(string $city, string $routeId, string $routeName): array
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
        return ['route' => $info['name'] ?? $routeName, 'route_id' => $rid, 'city' => $city, 'from' => $info['from'] ?? null,
            'to' => $info['to'] ?? null, 'directions' => $dirs, 'updated' => iso_time(now_taipei()), 'source' => 'open'];
    }

    $raw = tdx_cached(bus_path('StopOfRoute', $city, $routeName), WEEK);
    $live = fn($kind) => tdx_optional_live(bus_path($kind, $city, $routeName));
    $eta = $live('EstimatedTimeOfArrival');
    $near = $live('RealTimeNearStop');
    try {
        $shapes = tdx_cached(bus_path('Shape', $city, $routeName), MONTH, ['error_ttl' => 1800]);
    } catch (AppError $e) {
        $shapes = [];
    }
    $dirs = [];
    foreach ([0, 1] as $d) {
        $stops = pick_route_stops($raw, $routeId, $d);
        if (!$stops) {
            continue;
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
            $out[] = sheet_stop($s, isset($e['EstimateTime']) ? (int) $e['EstimateTime'] : null,
                isset($e['StopStatus']) ? (int) $e['StopStatus'] : null, $next ?: null, $buses[$s['id']] ?? []);
        }
        $dirs[] = ['direction' => $d, 'headsign' => end($out)['name'] ?? '', 'stops' => $out, 'shape' => pick_route_shape($shapes, $routeId, $d)];
    }
    if (!$dirs) {
        throw new AppError('找不到這條路線的站牌', 404);
    }
    return ['route' => $routeName, 'route_id' => $routeId, 'city' => $city, 'from' => $dirs[0]['stops'][0]['name'] ?? null,
        'to' => $dirs[0]['headsign'], 'directions' => $dirs, 'updated' => iso_time(now_taipei()), 'source' => 'tdx'];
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
function metro_line_sheet(string $op, string $line): array
{
    $model = metro_model($op);
    $now = now_taipei();
    $nowS = seconds_of_day($now);
    $pats = array_filter($model['patterns'], fn($p) => $p['line'] === $line);
    if (!$pats) {
        throw new AppError('找不到這條路線', 404);
    }
    uasort($pats, fn($a, $b) => count($b['stations']) <=> count($a['stations']));
    $main = reset($pats);
    $index = [array_flip($main['stations']), array_flip(array_reverse($main['stations']))];
    $dirOf = function (array $p) use ($index) {  // 這條路線跟主線同方向（0）還是反方向（1）
        $a = $index[0][$p['stations'][0]] ?? null;
        $b = $index[0][end($p['stations'])] ?? null;
        return ($a !== null && $b !== null && $a > $b) ? 1 : 0;
    };
    $dirs = [];
    foreach ([0, 1] as $d) {
        $ids = $d === 0 ? $main['stations'] : array_reverse($main['stations']);
        $names = $d === 0 ? $main['names'] : array_reverse($main['names']);
        $coords = $d === 0 ? $main['coords'] : array_reverse($main['coords']);
        $dirs[$d] = ['headsign' => end($names), 'stations' => array_map(fn($id, $n, $c) => ['id' => $id, 'name' => $n, 'lon' => $c[0], 'lat' => $c[1],
            'eta' => null], $ids, $names, $coords), 'trains' => []];
    }

    $board = null;
    try {
        $board = metro_board($op, $now, $model);
    } catch (AppError $e) {
    }
    $trains = metro_estimate_trains($model, $board, $now);
    $eta = [[], []];
    foreach ($trains as $t) {
        if (!isset($pats[$t['k']])) {
            continue;
        }
        $p = $pats[$t['k']];
        $d = $dirOf($p);
        $ia = $index[$d][$p['stations'][$t['i']]] ?? null;
        $ib = $index[$d][$p['stations'][$t['j']]] ?? null;
        if ($ia === null || $ib === null) {
            continue;  // 支線上的車
        }
        $dirs[$d]['trains'][] = ['pos' => round($ia + $t['frac'] * ($ib - $ia), 3), 'at' => $t['i'] === $t['j'], 'next' => $ib,
            'headsign' => $p['headsign'], 'source' => $t['source'], 'crowd' => null];
        $clock = metro_train_clock($p, $t);
        for ($m = $t['j']; $m < count($p['stations']); $m++) {  // 這班車到後面每一站還要多久
            $im = $index[$d][$p['stations'][$m]] ?? null;
            $wait = $p['offsets'][$m][0] - $clock;
            if ($im !== null && $wait >= 0 && (!isset($eta[$d][$im]) || $wait < $eta[$d][$im])) {
                $eta[$d][$im] = $wait;
            }
        }
    }
    // 看板有寫的話用看板（比推估準）
    foreach ($board ?? [] as $row) {
        $sid = $row['station'] ?? null;
        $dest = $row['dest'] ?? null;
        foreach ([0, 1] as $d) {
            $is = $index[$d][$sid] ?? null;
            $idest = $index[$d][$dest] ?? null;
            if ($is === null || $idest === null || $idest < $is || $row['eta'] === null) {
                continue;
            }
            $wait = max(0, $row['eta'] - max(0, $nowS - ($row['at'] ?? $nowS)));
            if (!isset($eta[$d][$is]) || ($row['full'] ?? false) || $wait < $eta[$d][$is]) {
                $eta[$d][$is] = $wait;
            }
        }
    }
    foreach ([0, 1] as $d) {
        foreach ($eta[$d] as $i => $w) {
            $dirs[$d]['stations'][$i]['eta'] = (int) round($w);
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
    return ['operator' => $op, 'operator_name' => METRO_OPERATORS[$op] ?? $op, 'line' => $line, 'name' => $info['line_name'],
        'color' => $info['color'], 'directions' => array_values($dirs), 'live' => (bool) $board, 'updated' => iso_time($now)];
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
