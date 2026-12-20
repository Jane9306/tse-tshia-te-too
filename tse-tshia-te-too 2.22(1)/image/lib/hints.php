<?php
// 給方案加上「站內、站牌」的小提示（全部查資料庫和已經下載的資料，不另外呼叫 TDX）：
//   捷運、輕軌：從幾號出口進站最近、出站走幾號出口離下一站（或目的地）最近
//   公車：上車的站牌在哪裡（TDX 站牌地址，例如「敦化南路一段236號前」）、公車往哪個方向開、站牌在路的哪一邊

require_once __DIR__ . '/geo.php';

const HINT_BEARING = [  // TDX 站牌 Bearing = 公車在這站往哪個方向開
    'E' => '東', 'W' => '西', 'S' => '南', 'N' => '北', 'NE' => '東北', 'NW' => '西北', 'SE' => '東南', 'SW' => '西南'];
const HINT_RIGHT_SIDE = [  // 臺灣靠右行駛：站牌在行車方向的右手邊
    'E' => '南', 'W' => '北', 'S' => '西', 'N' => '東', 'NE' => '東南', 'NW' => '東北', 'SE' => '西南', 'SW' => '西北'];

function hint_norm(?string $name): string
{
    return preg_replace('/(捷運|輕軌|車站|站)$/u', '', str_replace(['臺', ' ', '　'], ['台', '', ''], trim((string) $name)));
}

/** 方案的每一段加上提示；$o、$d 是這次查詢的起訖點 */
function journeys_add_hints(array &$journeys, array $o, array $d): void
{
    if (!db()) {
        return;
    }
    foreach ($journeys as &$j) {
        try {
            journey_add_hints($j, $o, $d);
        } catch (Throwable $e) {
            error_log('站內提示：' . $e->getMessage());
        }
    }
    unset($j);
}

function journey_add_hints(array &$j, array $o, array $d): void
{
    $legs = &$j['legs'];
    $quiet = ['walk', 'wait', 'station'];
    $rides = [];
    foreach ($legs as $k => $l) {
        if (!in_array($l['mode'], $quiet, true)) {
            $rides[] = $k;
        }
    }
    foreach ($rides as $n => $k) {
        $l = &$legs[$k];
        $prev = $n > 0 ? $legs[$rides[$n - 1]] : null;
        $next = $n + 1 < count($rides) ? $legs[$rides[$n + 1]] : null;
        if (in_array($l['mode'], ['metro', 'lightrail'], true)) {
            // TDX 規劃的步行段有時已經寫了出口（「西門站 出口1」）：用同一個，免得兩邊講的不一樣
            $before = hint_exit_token(array_slice($legs, $n > 0 ? $rides[$n - 1] + 1 : 0, $k - ($n > 0 ? $rides[$n - 1] + 1 : 0)));
            $after = hint_exit_token(array_slice($legs, $k + 1, ($next ? $rides[$n + 1] : count($legs)) - $k - 1));
            // 進站：從哪裡走過來（上一段車的下車點、出發地）；同一站換線不用出站
            if (!$prev || !hint_same_station($prev, 'to', $l, 'from')) {
                $from = $prev ? $prev['to'] : ($k > 0 && ($legs[0]['from']['lat'] ?? null) !== null ? $legs[0]['from'] : ['lat' => $o['lat'], 'lon' => $o['lon']]);
                $l['enter_hint'] = hint_metro_exit($l['from'], $from, $l['metro']['operator'] ?? null, $before);
            }
            if (!$next || !hint_same_station($l, 'to', $next, 'from')) {
                $to = $next ? $next['from'] : ['lat' => $d['lat'], 'lon' => $d['lon'], 'name' => $d['name'] ?? ''];
                $l['exit_hint'] = hint_metro_exit($l['to'], $to, $l['metro']['operator'] ?? null, $after);
                if ($l['exit_hint']) {  // 出站後要去哪裡：下一段車的上車站，或目的地
                    $l['exit_hint']['toward'] = $next ? (($next['from']['name'] ?? '') ?: '下一段') : '目的地';
                }
            }
        } elseif ($l['mode'] === 'bus') {
            $l['stop_hint'] = hint_bus_stop($l);
        }
        unset($l);
    }
    unset($legs);
}

/** 上一段下車、下一段上車是同一個捷運站（換線）：不用出站 */
function hint_same_station(array $a, string $ea, array $b, string $eb): bool
{
    if (!in_array($a['mode'], ['metro', 'lightrail'], true) || !in_array($b['mode'], ['metro', 'lightrail'], true)) {
        return false;
    }
    $p = $a[$ea];
    $q = $b[$eb];
    if (($p['lat'] ?? null) === null || ($q['lat'] ?? null) === null) {
        return hint_norm($p['name'] ?? '') === hint_norm($q['name'] ?? '');
    }
    return distance_m($p['lat'], $p['lon'], $q['lat'], $q['lon']) < 350 || hint_norm($p['name'] ?? '') === hint_norm($q['name'] ?? '');
}

/** 步行、進出站的地名裡寫的出口代號：「西門站 出口1」→ 1、「台北車站M8出口」→ M8 */
function hint_exit_token(array $legs): ?string
{
    foreach ($legs as $l) {
        foreach (['from', 'to'] as $e) {
            $name = (string) ($l[$e]['name'] ?? '');
            if (preg_match('/出口\s*([A-Za-z]*\d+[A-Za-z]?)|([A-Za-z]*\d+[A-Za-z]?)\s*號?出口/u', $name, $m)) {
                return strtoupper($m[1] !== '' ? $m[1] : $m[2]);
            }
        }
    }
    return null;
}

/** 某個捷運站離 $target 最近的出口（$prefer：TDX 已經指定的出口代號） */
function hint_metro_exit(array $station, array $target, ?string $op, ?string $prefer = null): ?array
{
    if (($station['lat'] ?? null) === null || ($target['lat'] ?? null) === null) {
        return null;
    }
    $lat = (float) $station['lat'];
    $lon = (float) $station['lon'];
    $dLat = 500 / M_PER_DEG_LAT;
    $dLon = 500 / M_PER_DEG_LON;
    // 同一站可能有好幾個代碼（台北車站 BL12、R10）：名稱一樣、在附近的都算
    $rows = db_query('SELECT station_id, operator_id, name_zh FROM metro_station WHERE lat BETWEEN ? AND ? AND lng BETWEEN ? AND ?',
        [$lat - $dLat, $lat + $dLat, $lon - $dLon, $lon + $dLon], true) ?? [];
    $want = hint_norm($station['name'] ?? '');
    $ids = [];
    foreach ($rows as $r) {
        if ($want === '' || hint_norm($r['name_zh']) === $want) {
            $ids[] = $r['station_id'];
        }
    }
    if (!empty($station['id']) && preg_match('/^[A-Z]+-/', (string) $station['id'])) {
        $ids[] = $station['id'];
    }
    $ids = array_values(array_unique($ids));
    if (!$ids) {
        return null;
    }
    $exits = db_query('SELECT exit_id, name_zh, description, elevator, escalator, lat, lng FROM metro_exit WHERE station_id IN ('
        . implode(',', array_fill(0, count($ids), '?')) . ') AND lat IS NOT NULL', $ids, true) ?? [];
    $best = null;
    $seen = [];
    foreach ($exits as $e) {
        $key = $e['name_zh'] ?: $e['exit_id'];
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $m = distance_m((float) $e['lat'], (float) $e['lng'], (float) $target['lat'], (float) $target['lon']);
        $hit = $prefer !== null && strtoupper(preg_replace('/\D*?([A-Za-z]*\d+[A-Za-z]?).*/u', '$1', $key)) === $prefer;
        if ($hit) {  // TDX 指定的出口：直接用
            $best = ['name' => hint_exit_name($key), 'm' => (int) round($m), 'elevator' => (bool) $e['elevator'],
                'escalator' => (bool) $e['escalator'], 'description' => $e['description'], 'lat' => (float) $e['lat'], 'lon' => (float) $e['lng'], 'count' => 0, 'fixed' => true];
            continue;
        }
        if (!empty($best['fixed'])) {
            continue;
        }
        if (!$best || $m < $best['m']) {
            $best = ['name' => hint_exit_name($key), 'm' => (int) round($m), 'elevator' => (bool) $e['elevator'],
                'escalator' => (bool) $e['escalator'], 'description' => $e['description'], 'lat' => (float) $e['lat'], 'lon' => (float) $e['lng'], 'count' => 0];
        }
    }
    if ($best) {
        $best['count'] = count($seen);
    }
    return $best && $best['count'] > 1 ? $best : null;  // 只有一個出口就不用講
}

/** 「出口1」→「1 號出口」；「M3出口」「M3」→「M3 出口」 */
function hint_exit_name(string $name): string
{
    $name = trim($name);
    if (preg_match('/^(?:出口)?\s*(\d+[A-Za-z]?)\s*(?:號)?(?:出口)?$/u', $name, $m)) {
        return $m[1] . ' 號出口';
    }
    if (preg_match('/^([A-Za-z]+\d+[A-Za-z]?)\s*(?:號)?(?:出口)?$/u', $name, $m)) {
        return strtoupper($m[1]) . ' 出口';
    }
    return $name;
}

/** 公車上車站牌：哪一個站牌（同一個路口常常有好幾個）、地址、公車往哪開、站牌在路的哪一邊 */
function hint_bus_stop(array $l): ?array
{
    $p = $l['from'];
    if (($p['lat'] ?? null) === null) {
        return null;
    }
    $route = trim(preg_replace('/\s.*$/u', '', (string) ($l['line'] ?? '')));
    $dLat = 250 / M_PER_DEG_LAT;
    $dLon = 250 / M_PER_DEG_LON;
    $box = [$p['lat'] - $dLat, $p['lat'] + $dLat, $p['lon'] - $dLon, $p['lon'] + $dLon];
    $rows = [];
    if (!empty($p['id'])) {  // 自訂路線：知道是哪個站牌
        $rows = db_query('SELECT stop_id, city, name_zh, bearing, lat, lng FROM bus_stop WHERE stop_id = ?', [$p['id']], true) ?? [];
    }
    if (!$rows && $route !== '') {  // 這條路線在附近的站牌，下車站在後面的那個方向優先
        $rows = db_query('SELECT s.stop_id, s.city, s.name_zh, s.bearing, s.lat, s.lng, rs.route_id, rs.direction, rs.sequence FROM bus_stop s
            JOIN bus_route_stop rs ON rs.stop_id = s.stop_id JOIN bus_route r ON r.route_id = rs.route_id
            WHERE r.name_zh = ? AND s.lat BETWEEN ? AND ? AND s.lng BETWEEN ? AND ?', array_merge([$route], $box), true) ?? [];
    }
    if (!$rows) {  // 名稱一樣、在附近的站牌
        $rows = db_query('SELECT stop_id, city, name_zh, bearing, lat, lng FROM bus_stop WHERE lat BETWEEN ? AND ? AND lng BETWEEN ? AND ?', $box, true) ?? [];
        $want = hint_norm($p['name'] ?? '');
        $rows = array_values(array_filter($rows, fn($r) => hint_norm($r['name_zh']) === $want));
    }
    if (!$rows) {
        return null;
    }
    // 這段會經過的站（沿途、下車站）：在哪個方向的後面，就是那個方向的站牌
    $ahead = array_fill_keys(array_filter(array_map('hint_norm', array_merge(array_column($l['via'] ?? [], 'name'), [$l['to']['name'] ?? '']))), true);
    $score = function ($r) use ($p, $ahead) {
        $m = distance_m((float) $r['lat'], (float) $r['lng'], (float) $p['lat'], (float) $p['lon']);
        $later = 0;
        if (isset($r['route_id']) && $ahead) {
            $x = db_query('SELECT s.name_zh FROM bus_route_stop rs JOIN bus_stop s ON s.stop_id = rs.stop_id
                WHERE rs.route_id = ? AND rs.direction = ? AND rs.sequence > ?', [$r['route_id'], $r['direction'], $r['sequence']], true) ?? [];
            foreach ($x as $s) {
                if (isset($ahead[hint_norm($s['name_zh'])])) {
                    $later = 1;
                    break;
                }
            }
        }
        return [-$later, $m];  // 會開到下車站的方向優先，再來是近的
    };
    usort($rows, fn($a, $b) => $score($a) <=> $score($b));
    $s = $rows[0];
    $bearing = strtoupper(trim((string) $s['bearing']));
    $addr = bus_stop_address($s['city'], $s['stop_id']);
    if ($addr === null && !$bearing) {
        return null;
    }
    return ['id' => $s['stop_id'], 'address' => $addr, 'heading' => HINT_BEARING[$bearing] ?? null, 'side' => HINT_RIGHT_SIDE[$bearing] ?? null,
        'lat' => (float) $s['lat'], 'lon' => (float) $s['lng']];
}

/**
 * 站牌地址（TDX 站牌資料的 StopAddress，例如「敦化南路1段236號前(向南)」）。
 * 用建資料庫時已經下載的檔案整理成「站牌 → 地址」的小表，不另外呼叫 TDX；還沒下載過就回傳 null。
 */
function bus_stop_address(string $city, string $stopId): ?string
{
    static $maps = [];
    if (!isset($maps[$city])) {
        $maps[$city] = cache_peek("bus-addr:$city", 45 * DAY) ?? bus_stop_address_build($city);
    }
    $a = $maps[$city][$stopId] ?? null;
    return $a === null || $a === '' ? null : $a;
}

function bus_stop_address_build(string $city, $raw = null): array
{
    $path = $city === INTERCITY ? 'v2/Bus/Stop/InterCity' : "v2/Bus/Stop/City/$city";
    $raw = $raw ?? cache_peek("tdx:$path", 120 * DAY);
    if ($raw === null) {
        return [];
    }
    $map = [];
    foreach (unwrap($raw) as $s) {
        $id = (string) ($s['StopUID'] ?? '');
        $a = trim((string) ($s['StopAddress'] ?? ''));
        if ($id !== '' && $a !== '') {
            $map[$id] = mb_substr($a, 0, 60);
        }
    }
    cache_put("bus-addr:$city", $map);
    return $map;
}
