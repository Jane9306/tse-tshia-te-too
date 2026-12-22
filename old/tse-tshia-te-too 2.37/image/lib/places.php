<?php
// 地點搜尋、附近站點、地圖畫面範圍內的站點：查 MariaDB 的 place 表。
//
// 公車站牌在 TDX 裡每條路線、每個方向各有一個代碼，同一個站可能有十幾個。
// 搜尋結果裡「同名、400 公尺內」的站牌合成一個站（使用者本來就不知道自己會搭哪一路），
// 合併後的代碼長這樣：busgroup:公館@25.01449,121.53441

const KIND_ORDER = ['air' => 0, 'thsr' => 0, 'tra' => 1, 'ferry' => 1, 'metro' => 2, 'lightrail' => 3, 'hub' => 4, 'bus' => 5, 'bike' => 6, 'place' => 7];
const STATION_KINDS = ['tra', 'thsr', 'metro', 'lightrail', 'bike', 'bus', 'air', 'ferry'];
const BUS_GROUP_M = 400;
const PLACE_COLUMNS = 'id, name, kind, operator, line_names, city, hub_id, lat, lng';

function kind_order_sql(): string
{
    return "CASE kind WHEN 'thsr' THEN 0 WHEN 'tra' THEN 1 WHEN 'metro' THEN 2 WHEN 'lightrail' THEN 3 "
        . "WHEN 'hub' THEN 4 WHEN 'bus' THEN 5 ELSE 6 END";
}

function split_lines($text): array
{
    if (is_array($text)) {
        return array_values(array_filter($text));
    }
    return array_values(array_filter(explode('、', (string) $text), fn($t) => $t !== ''));
}

function line_sort_key(string $name): array
{
    return preg_match('/^(\d+)/', $name, $m) ? [0, (int) $m[1], $name] : [1, 0, $name];
}

function bus_group_id(string $name, float $lat, float $lng): string
{
    return sprintf('busgroup:%s@%.5f,%.5f', $name, $lat, $lng);
}

function parse_bus_group(string $id): ?array
{
    if (!preg_match('/^busgroup:(.+)@(-?\d+(?:\.\d+)?),(-?\d+(?:\.\d+)?)$/u', $id, $m)) {
        return null;
    }
    return [$m[1], (float) $m[2], (float) $m[3]];
}

/**
 * 合併成「使用者認得的一個站」，回傳 [[站, [原本的站點代碼們]], ...]：
 * - 軌道車站：同營運單位、同名（例如捷運台北車站有 BL12、R10 兩個代碼）
 * - 公車站牌：同名而且在 400 公尺內就合成一站，路線全部列出來
 */
function group_places(array $rows): array
{
    $merged = [];
    $members = [];
    $seeds = [];
    foreach ($rows as $r) {
        $r['lat'] = (float) $r['lat'];
        $r['lng'] = (float) $r['lng'];
        if ($r['kind'] === 'bus') {
            $key = null;
            foreach ($seeds[$r['name']] ?? [] as [$lat, $lng, $k]) {
                if (distance_m($lat, $lng, $r['lat'], $r['lng']) <= BUS_GROUP_M) {
                    $key = $k;
                    break;
                }
            }
            if ($key === null) {
                $key = 'bus|' . $r['name'] . '|' . count($seeds[$r['name']] ?? []);
                $seeds[$r['name']][] = [$r['lat'], $r['lng'], $key];
            }
        } else {
            $key = $r['operator'] . '|' . $r['name'];
        }
        if (!isset($merged[$key])) {
            $merged[$key] = $r + ['_n' => 1, '_lat' => $r['lat'], '_lng' => $r['lng']];
            $merged[$key]['lines'] = split_lines($r['line_names'] ?? $r['lines'] ?? '');
            $members[$key] = [$r['id']];
            continue;
        }
        $m = &$merged[$key];
        $members[$key][] = $r['id'];
        foreach (split_lines($r['line_names'] ?? $r['lines'] ?? '') as $line) {
            if (!in_array($line, $m['lines'], true)) {
                $m['lines'][] = $line;
            }
        }
        if (isset($r['distance']) && (!isset($m['distance']) || $r['distance'] < $m['distance'])) {
            $m['distance'] = $r['distance'];
        }
        if (empty($m['hub_id']) && !empty($r['hub_id'])) {
            $m['hub_id'] = $r['hub_id'];
        }
        if ($r['kind'] === 'bus') {  // 位置取所有站牌的中心（馬路兩側的中間）
            $m['_n']++;
            $m['_lat'] += $r['lat'];
            $m['_lng'] += $r['lng'];
        }
        unset($m);
    }
    $out = [];
    foreach ($merged as $key => $r) {
        $lat = $r['lat'];
        $lng = $r['lng'];
        $id = $r['id'];
        if ($r['kind'] === 'bus') {
            usort($r['lines'], fn($a, $b) => line_sort_key($a) <=> line_sort_key($b));
            if ($r['_n'] > 1) {
                $lat = $r['_lat'] / $r['_n'];
                $lng = $r['_lng'] / $r['_n'];
                $id = bus_group_id($r['name'], $lat, $lng);
            }
        }
        $parts = station_name_parts((string) $r['name']);
        $codes = $parts['codes'];
        if (in_array($r['kind'], ['metro', 'lightrail'], true)) {  // 捷運站碼：metro:TRTC:BL12 → BL12（同站的兩個代碼都列）
            foreach ($members[$key] as $mid) {
                if (preg_match('/^(?:metro|lightrail):[^:]+:([A-Za-z]{1,3}\d{1,3}[A-Za-z]?)$/', (string) $mid, $mm) && !in_array($mm[1], $codes, true)) {
                    $codes[] = $mm[1];
                }
            }
        }
        $place = ['id' => $id, 'name' => $parts['name'], 'kind' => $r['kind'], 'operator' => $r['operator'],
            'lines' => $r['lines'], 'city' => $r['city'] ?? '', 'lat' => round($lat, 6), 'lon' => round($lng, 6)];
        if ($codes) {
            $place['codes'] = $codes;
        }
        if (($place['city'] ?? '') === '' || isset(CITY_NAMES[$place['city']])) {  // 縣市中文名（候選清單分得出臺北、臺中的「市政府」）
            require_once __DIR__ . '/legshape.php';
            $place['city_name'] = CITY_NAMES[$place['city'] ?: nearest_city($lat, $lng)] ?? '';
        }
        if (isset($r['distance'])) {
            $place['distance'] = (int) round($r['distance']);
        }
        if (!empty($r['hub_id'])) {
            $place['hub_id'] = $r['hub_id'];
        }
        $out[] = [$place, $members[$key]];
    }
    return $out;
}

function merge_places(array $rows): array
{
    return array_map(fn($g) => $g[0], group_places($rows));
}

/**
 * 常見的簡稱 → 真正的站名（都是 normalize() 之後的寫法：臺→台、去掉「車站」「站」）。
 * 只放很確定的；地標（例如臺灣大學本身）交給 Google 或 OpenStreetMap 查。
 */
const PLACE_ALIASES = [
    '北車' => ['台北'], '台北站' => ['台北'], '北火' => ['台北'],
    '台大' => ['公館', '台大醫院'], '師大' => ['古亭', '台電大樓'], '101' => ['台北101/世貿', '台北101'],
    '西門町' => ['西門'], '松機' => ['松山機場'], '桃機' => ['機場第一航廈', '機場第二航廈'],
    '桃園機場' => ['機場第一航廈', '機場第二航廈'], '小碧潭' => ['小碧潭'], '高雄車' => ['高雄'],
];

/**
 * 同一級（完全相同、開頭相同…）裡，離參考點（起點、地圖中心）同一個生活圈的排前面（驗收單 P1：「市政府」先出現臺中）。
 * 生活圈＝CITY_REGION（北部、中部、南部）；沒有參考點就不動原本的順序。
 */
function rank_by_area(array $places, ?float $lat, ?float $lon): array
{
    if ($lat === null || $lon === null) {
        return $places;
    }
    require_once __DIR__ . '/legshape.php';
    $refCity = nearest_city($lat, $lon);
    $refArea = CITY_REGION[$refCity] ?? $refCity;
    foreach ($places as $i => &$p) {
        $city = nearest_city((float) $p['lat'], (float) $p['lon']);
        $p['_k'] = [$p['_rnk'] ?? 2, (CITY_REGION[$city] ?? $city) === $refArea ? 0 : 1, $i];
    }
    unset($p);
    usort($places, fn($a, $b) => $a['_k'] <=> $b['_k']);
    return array_map(function ($p) { unset($p['_k']); return $p; }, $places);
}

/** 名稱搜尋：簡稱對到的站 > 完全相同 > 開頭相同 > 包含；同一級先放同生活圈的，再依運具、名稱長短排序 */
function search_places(string $q, int $limit = 8, ?float $lat = null, ?float $lon = null): array
{
    $nq = normalize($q);
    if ($nq === '' || !db_ready()) {
        return [];
    }
    $alias = [];
    foreach (PLACE_ALIASES[$nq] ?? [] as $target) {
        $alias = array_merge($alias, db_query('SELECT ' . PLACE_COLUMNS . ', -1 AS rnk FROM place WHERE search = ? ORDER BY ' . kind_order_sql()
            . ' LIMIT 20', [$target]) ?? []);
    }
    if ($alias) {
        $rows = db_query('SELECT ' . PLACE_COLUMNS . ', CASE WHEN search = ? THEN 0 WHEN search LIKE ? THEN 1 ELSE 2 END AS rnk
            FROM place WHERE search LIKE ? ORDER BY rnk, ' . kind_order_sql() . ', LENGTH(name) LIMIT ' . (int) ($limit * 10),
            [$nq, "$nq%", "%$nq%"]) ?? [];
        $seen = [];
        $all = [];
        foreach (merge_places_ranked(array_merge($alias, $rows)) as $pl) {
            if (!isset($seen[$pl['id']])) {
                $seen[$pl['id']] = true;
                $all[] = $pl;
            }
        }
        return strip_rank(array_slice(rank_by_area($all, $lat, $lon), 0, $limit));
    }
    // normalize() 已經拿掉 % 和 _，所以可以直接放進 LIKE
    $rows = db_query('SELECT ' . PLACE_COLUMNS . ', CASE WHEN search = ? THEN 0 WHEN search LIKE ? THEN 1 ELSE 2 END AS rnk
        FROM place WHERE search LIKE ? ORDER BY rnk, ' . kind_order_sql() . ', LENGTH(name) LIMIT ' . (int) ($limit * 10),
        [$nq, "$nq%", "%$nq%"]) ?? [];
    return strip_rank(array_slice(rank_by_area(merge_places_ranked($rows), $lat, $lon), 0, $limit));
}

/** merge_places，但留著每個站最好的一級（rnk）給 rank_by_area 用 */
function merge_places_ranked(array $rows): array
{
    $best = [];
    foreach ($rows as $r) {
        $best[$r['id']] = min($best[$r['id']] ?? 9, (int) ($r['rnk'] ?? 2));
    }
    return array_map(function ($g) use ($best) {
        [$place, $ids] = $g;
        $place['_rnk'] = min(array_map(fn($id) => $best[$id] ?? 9, $ids));
        return $place;
    }, group_places($rows));
}

function strip_rank(array $places): array
{
    return array_map(function ($p) { unset($p['_rnk']); return $p; }, $places);
}

/** 經緯度方框（先用方框篩，資料庫才用得到 lat、lng 的索引），再算真正的距離 */
function bbox_around(float $lat, float $lng, float $radius): array
{
    $dLat = $radius / 110574;
    $dLng = $radius / (111320 * cos(deg2rad($lat)));
    return [$lat - $dLat, $lat + $dLat, $lng - $dLng, $lng + $dLng];
}

function nearby_rows(float $lat, float $lng, float $radius, array $kinds, int $max = 300): array
{
    if (!db_ready() || !$kinds) {
        return [];
    }
    [$s, $n, $w, $e] = bbox_around($lat, $lng, $radius);
    $in = implode(',', array_fill(0, count($kinds), '?'));
    $rows = db_query('SELECT ' . PLACE_COLUMNS . " FROM place WHERE lat BETWEEN ? AND ? AND lng BETWEEN ? AND ? AND kind IN ($in)",
        array_merge([$s, $n, $w, $e], $kinds)) ?? [];
    $hits = [];
    foreach ($rows as $r) {
        $d = distance_m($lat, $lng, (float) $r['lat'], (float) $r['lng']);
        if ($d <= $radius) {
            $hits[] = $r + ['distance' => $d];
        }
    }
    usort($hits, fn($a, $b) => $a['distance'] <=> $b['distance']);
    return array_slice($hits, 0, $max);
}

function nearby_places(float $lat, float $lng, float $radius = 500, ?array $kinds = null, int $limit = 30): array
{
    return array_slice(merge_places(nearby_rows($lat, $lng, $radius, $kinds ?: STATION_KINDS, $limit * 6)), 0, $limit);
}

/** 地圖畫面範圍內的站點（給地圖畫車站圖層） */
function places_in_view(float $west, float $south, float $east, float $north, array $kinds, int $limit = 1500): array
{
    if (!db_ready() || !$kinds) {
        return ['places' => [], 'truncated' => false];
    }
    $in = implode(',', array_fill(0, count($kinds), '?'));
    $rows = db_query('SELECT ' . PLACE_COLUMNS . " FROM place WHERE lat BETWEEN ? AND ? AND lng BETWEEN ? AND ? AND kind IN ($in)
        ORDER BY " . kind_order_sql() . ' LIMIT ' . (int) $limit, array_merge([$south, $north, $west, $east], $kinds)) ?? [];
    return ['places' => merge_places($rows), 'truncated' => count($rows) >= $limit];
}

/** 合併後的公車站 → [站, [每個站牌的 StopUID]] */
function bus_group(string $placeId): array
{
    $parsed = parse_bus_group($placeId);
    if (!$parsed || !db_ready()) {
        return [null, []];
    }
    [$name, $lat, $lng] = $parsed;
    [$s, $n, $w, $e] = bbox_around($lat, $lng, BUS_GROUP_M * 2);
    $rows = [];
    foreach (db_query('SELECT ' . PLACE_COLUMNS . " FROM place WHERE kind = 'bus' AND name = ? AND lat BETWEEN ? AND ? AND lng BETWEEN ? AND ?",
        [$name, $s, $n, $w, $e]) ?? [] as $r) {
        $rows[] = $r + ['distance' => distance_m($lat, $lng, (float) $r['lat'], (float) $r['lng'])];
    }
    $groups = group_places($rows);
    if (!$groups) {
        return [null, []];
    }
    usort($groups, fn($a, $b) => distance_m($lat, $lng, $a[0]['lat'], $a[0]['lon']) <=> distance_m($lat, $lng, $b[0]['lat'], $b[0]['lon']));
    [$place, $ids] = $groups[0];
    unset($place['distance']);
    return [$place, array_map(fn($id) => preg_replace('/^bus:/', '', $id), $ids)];
}

/** 用代碼找一個站點 */
function get_place(string $id): ?array
{
    if (str_starts_with($id, 'busgroup:')) {
        return bus_group($id)[0];
    }
    if (!db_ready()) {
        return null;
    }
    $rows = db_query('SELECT ' . PLACE_COLUMNS . ' FROM place WHERE id = ?', [$id]);
    if (!$rows) {
        return null;
    }
    $r = $rows[0];
    return ['id' => $r['id'], 'name' => $r['name'], 'kind' => $r['kind'], 'operator' => $r['operator'],
        'lines' => split_lines($r['line_names']), 'city' => $r['city'], 'lat' => round((float) $r['lat'], 6),
        'lon' => round((float) $r['lng'], 6)] + ($r['hub_id'] ? ['hub_id' => $r['hub_id']] : []);
}

/** 資料庫找不到時，用 OpenStreetMap 的 Nominatim 查地標或地址（例如「臺灣大學」） */
function geocode(string $q, int $limit = 5): array
{
    if (!NOMINATIM || mb_strlen(trim($q)) < 2) {
        return [];
    }
    return cache_get('geocode:' . normalize($q), 7 * DAY, function () use ($q, $limit) {
        $url = 'https://nominatim.openstreetmap.org/search?' . http_build_query([
            'q' => $q, 'format' => 'jsonv2', 'countrycodes' => 'tw', 'limit' => $limit, 'accept-language' => 'zh-TW']);
        $out = [];
        foreach (http_json($url, ['timeout' => 10]) ?: [] as $r) {
            $name = trim(explode(',', (string) ($r['name'] ?? '') ?: (string) ($r['display_name'] ?? ''))[0]);
            if ($name === '' || !isset($r['lat'], $r['lon'])) {
                continue;
            }
            $parts = array_map('trim', explode(',', (string) ($r['display_name'] ?? '')));
            $out[] = ['id' => sprintf('geo:%.6f,%.6f', $r['lat'], $r['lon']), 'name' => $name, 'kind' => 'place',
                'operator' => '地點', 'lines' => [], 'city' => implode(' ', array_slice(array_reverse($parts), 2, 2)),
                'lat' => round((float) $r['lat'], 6), 'lon' => round((float) $r['lon'], 6)];
        }
        return $out;
    }, ['error_ttl' => 120]);
}
