<?php
// 臺鐵、高鐵票價：TDX 旅運規劃常常沒有算鐵路段的錢，用起訖站票價（ODFare）補上，再加進整趟的總車資
require_once __DIR__ . '/tdx.php';
require_once __DIR__ . '/maas.php';

/** 「台北」「臺北車站」→「臺北」，比對站名用 */
function fare_station_key(string $name): string
{
    return preg_replace('/(火車站|車站|站)$/u', '', str_replace('台', '臺', trim($name)));
}

/** 行程某一端（名稱、座標）→ 臺鐵或高鐵的車站代碼 */
function fare_station_id(string $system, array $end): ?string
{
    static $stations = [];
    $stations[$system] ??= db_query('SELECT id, name, lat, lng FROM place WHERE kind = ?', [$system], true) ?? [];
    $key = fare_station_key((string) ($end['name'] ?? ''));
    $best = null;
    $bestD = 1500.0;  // 名字對不上時，1.5 公里內最近的站
    foreach ($stations[$system] as $s) {
        if ($key !== '' && fare_station_key($s['name']) === $key) {
            return substr($s['id'], strlen($system) + 1);
        }
        if (isset($end['lat'], $end['lon'])) {
            $d = distance_m((float) $end['lat'], (float) $end['lon'], (float) $s['lat'], (float) $s['lng']);
            if ($d < $bestD) {
                [$best, $bestD] = [substr($s['id'], strlen($system) + 1), $d];
            }
        }
    }
    return $best;
}

/** 列車種類 → 票價等級：0 區間、1 莒光（中間價）、2 自強（最貴） */
function fare_train_rank(string $text): int
{
    if (preg_match('/(自強|普悠瑪|太魯閣|EMU3000|新自強)/u', $text)) {
        return 2;
    }
    if (preg_match('/(莒光|復興)/u', $text)) {
        return 1;
    }
    return preg_match('/(區間|普快|區快)/u', $text) ? 0 : 2;  // 看不出來就用自強（寧可多估不要少估）
}

/** 從 ODFare 回應找出成人單程、標準車廂的票價；臺鐵依車種挑一個 */
function fare_pick($raw, string $system, int $rank = 2): ?int
{
    $groups = [];  // 每一種車（TrainType）一個價錢
    $walk = function ($node, $trainType) use (&$walk, &$groups) {
        if (!is_array($node)) {
            return;
        }
        $trainType = $node['TrainType'] ?? $trainType;
        if (isset($node['Fares']) && is_array($node['Fares'])) {
            $want = null;
            foreach ($node['Fares'] as $f) {
                $ticket = (int) ($f['TicketType'] ?? 1);
                $class = (int) ($f['FareClass'] ?? 1);
                $cabin = (int) ($f['CabinClass'] ?? 1);
                if ($ticket === 1 && $class === 1 && $cabin === 1 && isset($f['Price'])) {
                    $want = $want === null ? (int) $f['Price'] : min($want, (int) $f['Price']);
                }
            }
            if ($want !== null && $want > 0) {
                $groups[(string) $trainType] = isset($groups[(string) $trainType]) ? min($groups[(string) $trainType], $want) : $want;
            }
            return;
        }
        foreach ($node as $child) {
            $walk($child, $trainType);
        }
    };
    $walk($raw, '');
    if (!$groups) {
        return null;
    }
    $prices = array_values(array_unique(array_values($groups)));
    sort($prices);
    if ($system === 'thsr' || count($prices) === 1) {
        return $system === 'thsr' ? max($prices) : $prices[0];
    }
    if ($rank === 0) {
        return $prices[0];
    }
    if ($rank === 1 && count($prices) >= 3) {
        return $prices[count($prices) - 2];
    }
    return end($prices);
}

/** 一段臺鐵或高鐵的票價；查不到回傳 null */
function rail_fare(string $system, array $from, array $to, string $trainText = ''): ?int
{
    $a = fare_station_id($system, $from);
    $b = fare_station_id($system, $to);
    if (!$a || !$b || $a === $b) {
        return null;
    }
    $paths = $system === 'thsr' ? ["v2/Rail/THSR/ODFare/$a/to/$b"] : ["v3/Rail/TRA/ODFare/$a/to/$b", "v2/Rail/TRA/ODFare/$a/to/$b"];
    foreach ($paths as $path) {
        try {
            $raw = tdx_cached($path, MONTH, ['error_ttl' => DAY, 'priority' => 'high']);
        } catch (AppError $e) {
            continue;
        }
        $price = fare_pick($raw, $system, fare_train_rank($trainText));
        if ($price !== null) {
            return $price;
        }
    }
    return null;
}

/** 行程裡沒有票價的臺鐵、高鐵段補上票價，再重算整趟總車資 */
function journeys_add_rail_fares(array &$journeys): void
{
    foreach ($journeys as &$j) {
        $added = 0;
        $others = 0;
        foreach ($j['legs'] as &$l) {
            if (in_array($l['mode'], ['tra', 'thsr'], true) && $l['fare'] === null) {
                $price = rail_fare($l['mode'], $l['from'], $l['to'], trim(($l['name'] ?? '') . ' ' . ($l['line'] ?? '')));
                if ($price !== null) {
                    $l['fare'] = $price;
                    $l['fare_note'] = $l['mode'] === 'thsr' ? '標準車廂對號座' : '全票';
                    $added += $price;
                }
            } elseif ($l['fare'] !== null && !in_array($l['mode'], QUIET_MODES, true)) {
                $others += $l['fare'];
            }
        }
        unset($l);
        if ($added > 0) {
            if ($j['fare'] === null) {
                $j['fare'] = (int) round($others + $added);
            } elseif ($j['fare'] - $others < 0.8 * $added) {  // TDX 的總價還沒算到鐵路段才加
                $j['fare'] = (int) round($j['fare'] + $added);
            }
        }
        $transit = array_filter($j['legs'], fn($l) => !in_array($l['mode'], QUIET_MODES, true) && $l['mode'] !== 'bike');
        $j['fare_partial'] = $j['fare'] !== null && in_array(null, array_column($transit, 'fare'), true);
    }
    unset($j);
}

// ---------- 捷運、輕軌票價 ----------
// TDX 旅運規劃常常沒有給捷運段的票價（畫面就會寫「票價未知」）：用業者的起訖站票價表補上。
// 整張表一個月下載一次（只要起站、迄站、票價三個欄位），整理成「起站>迄站 → 成人單程票價」的小表。

/** 某家捷運、輕軌業者全部起訖站的成人單程票價 */
function metro_fare_table(string $op): array
{
    static $tables = [];
    if (!preg_match('/^[A-Z]{2,8}$/', $op)) {
        return [];
    }
    if (!isset($tables[$op])) {
        try {
            $tables[$op] = cache_get("metro-fare:$op", MONTH, function () use ($op) {
                $raw = tdx_get("v2/Rail/Metro/ODFare/$op", ['$select' => 'OriginStationID,DestinationStationID,Fares'], 'high');
                $map = [];
                foreach (unwrap($raw) as $r) {
                    $price = null;
                    $any = null;
                    foreach ($r['Fares'] ?? [] as $f) {
                        if (!isset($f['Price']) || (int) $f['Price'] <= 0) {
                            continue;
                        }
                        $p = (int) $f['Price'];
                        if ((int) ($f['FareClass'] ?? 1) === 1) {  // 成人
                            $any = $any === null ? $p : min($any, $p);
                            if ((int) ($f['TicketType'] ?? 1) === 1) {  // 單程票
                                $price = $price === null ? $p : min($price, $p);
                            }
                        }
                    }
                    if (($price ?? $any) !== null && isset($r['OriginStationID'], $r['DestinationStationID'])) {
                        $map[$r['OriginStationID'] . '>' . $r['DestinationStationID']] = $price ?? $any;
                    }
                }
                return $map;
            }, ['error_ttl' => 3600, 'max_stale' => 3 * MONTH]);
        } catch (AppError $e) {
            $tables[$op] = [];
        }
    }
    return $tables[$op];
}

/** 行程某一端（名稱、座標）→ 這家捷運的車站代碼（轉乘站可能有好幾個：台北車站 BL12、R10） */
function metro_fare_codes(string $op, array $end): array
{
    if (!isset($end['lat'], $end['lon'])) {
        return [];
    }
    $lat = (float) $end['lat'];
    $lon = (float) $end['lon'];
    $rows = db_query('SELECT code, name_zh, lat, lng FROM metro_station WHERE operator_id = ? AND lat BETWEEN ? AND ? AND lng BETWEEN ? AND ?',
        [$op, $lat - 0.006, $lat + 0.006, $lon - 0.0065, $lon + 0.0065], true) ?? [];
    $key = fare_station_key((string) ($end['name'] ?? ''));
    $named = array_values(array_filter($rows, fn($r) => $key !== '' && fare_station_key($r['name_zh']) === $key));
    if ($named) {
        return array_column($named, 'code');
    }
    usort($rows, fn($a, $b) => distance_m($lat, $lon, (float) $a['lat'], (float) $a['lng']) <=> distance_m($lat, $lon, (float) $b['lat'], (float) $b['lng']));
    return $rows && distance_m($lat, $lon, (float) $rows[0]['lat'], (float) $rows[0]['lng']) < 400 ? [$rows[0]['code']] : [];
}

/** 一趟捷運（可能換了好幾條線，出站前都算同一趟）的票價 */
function metro_fare(string $op, array $from, array $to): ?int
{
    $table = metro_fare_table($op);
    if (!$table) {
        return null;
    }
    foreach (metro_fare_codes($op, $from) as $a) {
        foreach (metro_fare_codes($op, $to) as $b) {
            if (isset($table["$a>$b"])) {
                return $table["$a>$b"];
            }
        }
    }
    return null;
}

/**
 * 行程裡沒有票價的捷運段補上票價。同一家捷運連續搭（中間只有站內轉乘）算一趟：
 * 票價記在第一段，後面幾段記 0（fare_note：同一趟），再重算整趟總車資。
 */
function journeys_add_metro_fares(array &$journeys): void
{
    foreach ($journeys as &$j) {
        $legs = &$j['legs'];
        $added = 0;
        $others = 0;
        $n = count($legs);
        for ($i = 0; $i < $n; $i++) {
            $l = $legs[$i];
            if (in_array($l['mode'], QUIET_MODES, true) || $l['mode'] === 'bike') {
                continue;
            }
            $op = $l['metro']['operator'] ?? null;
            if (!in_array($l['mode'], ['metro', 'lightrail'], true) || !$op) {
                $others += $l['fare'] ?? 0;
                continue;
            }
            // 這一趟：後面同一家業者的捷運段，中間只隔進出站、走路（站內轉乘）
            $last = $i;
            for ($k = $i + 1; $k < $n; $k++) {
                $m = $legs[$k]['mode'];
                if (!empty($legs[$k]['out_of_station'])) {
                    break;  // 中間出站走到另一站：下一段重新計費，不是站內轉乘
                }
                if (in_array($m, ['walk', 'station', 'wait'], true)) {
                    continue;
                }
                if (in_array($m, ['metro', 'lightrail'], true) && ($legs[$k]['metro']['operator'] ?? null) === $op) {
                    $last = $k;
                    continue;
                }
                break;
            }
            $known = array_filter(array_map(fn($x) => $legs[$x]['fare'] ?? null, range($i, $last)), fn($f) => $f !== null);
            if (count($known) === 0) {
                $price = metro_fare($op, $l['from'], $legs[$last]['to']);
                if ($price !== null) {
                    for ($x = $i; $x <= $last; $x++) {
                        if (in_array($legs[$x]['mode'], ['metro', 'lightrail'], true)) {
                            $legs[$x]['fare'] = $x === $i ? $price : 0;
                            $legs[$x]['fare_note'] = $x === $i ? ($last > $i ? '整趟（站內轉乘不另收）' : '單程票') : '同一趟';
                        }
                    }
                    $added += $price;
                }
            } else {
                $others += array_sum($known);
            }
            $i = $last;
        }
        unset($legs);
        if ($added > 0) {
            if ($j['fare'] === null) {
                $j['fare'] = (int) round($others + $added);
            } elseif ($j['fare'] - $others < 0.8 * $added) {  // TDX 的總價還沒算到捷運段才加
                $j['fare'] = (int) round($j['fare'] + $added);
            }
        }
        $transit = array_filter($j['legs'], fn($l) => !in_array($l['mode'], QUIET_MODES, true) && $l['mode'] !== 'bike');
        $j['fare_partial'] = $j['fare'] !== null && in_array(null, array_column($transit, 'fare'), true);
    }
    unset($j);
}
