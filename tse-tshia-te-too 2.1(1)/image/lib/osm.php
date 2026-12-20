<?php
// 捷運、輕軌的軌道形狀：從 OpenStreetMap（Overpass API）抓每條路線實際的軌道位置，比 TDX 的路線形狀精確。
// 結果整理成和 TDX Shape 一樣的格式：[['LineID' => 'R', 'Geometry' => 'LINESTRING(...)'], ...]，一個月更新一次。
define('OVERPASS_URL', env('OVERPASS_URL', 'https://overpass-api.de/api/interpreter'));
define('OSM_SHAPES', env_flag('OSM_SHAPES', true));

// 每個系統：OSM 的路線種類、名稱裡會出現的字、大約範圍 [南, 西, 北, 東]
const OSM_METRO = [
    'TRTC' => [['subway', 'monorail'], '/臺北捷運|台北捷運|Taipei Metro/u', [24.95, 121.40, 25.18, 121.65]],
    'NTMC' => [['subway', 'monorail', 'light_rail'], '/環狀線|Circular/u', [24.96, 121.43, 25.07, 121.55]],
    'NTDLRT' => [['light_rail', 'tram'], '/淡海|Danhai/u', [25.13, 121.40, 25.21, 121.48]],
    'NTALRT' => [['light_rail', 'tram'], '/安坑|Ankeng/u', [24.93, 121.48, 24.99, 121.53]],
    'TYMC' => [['subway', 'train', 'light_rail'], '/機場|Airport/u', [24.95, 121.18, 25.10, 121.53]],
    'TMRT' => [['subway', 'light_rail'], '/臺中捷運|台中捷運|Taichung/u', [24.10, 120.58, 24.20, 120.72]],
    'KRTC' => [['subway'], '/高雄捷運|高雄都會捷運|Kaohsiung/u', [22.52, 120.26, 22.80, 120.43]],
    'KLRT' => [['light_rail', 'tram'], '/輕軌|Light Rail/u', [22.58, 120.26, 22.68, 120.36]],
];

function osm_query(string $op): string
{
    [$routes, , $b] = OSM_METRO[$op];
    $bbox = implode(',', $b);
    return '[out:json][timeout:90];relation["type"="route"]["route"~"^(' . implode('|', $routes) . ')$"](' . $bbox . ');out geom;';
}

/** 這條 OSM 路線是哪一條線（R、BL…）：先看 ref，再看名稱裡有沒有線名 */
function osm_line_id(string $op, array $tags): ?string
{
    $ref = strtoupper(trim((string) ($tags['ref'] ?? '')));
    $known = [];
    foreach (LINE_NAMES as $k => $name) {
        if (str_starts_with($k, "$op:")) {
            $known[substr($k, strlen($op) + 1)] = $name;
        }
    }
    if ($ref !== '' && isset($known[$ref])) {
        return $ref;
    }
    $squash = fn($t) => preg_replace('/[\s\-－:：()（）・·]/u', '', $t);
    $text = $squash(implode(' ', [$tags['name'] ?? '', $tags['name:zh'] ?? '', $tags['name:zh-Hant'] ?? '', $tags['ref'] ?? '']));
    $best = null;
    foreach ($known as $id => $name) {  // 名稱比較長的先比（「淡海輕軌藍海線」比「淡海輕軌」準）
        $hit = mb_strpos($text, $squash($name)) !== false;
        if (!$hit && preg_match('/(..線)$/u', $name, $m)) {  // OSM 只寫「綠山線」也算
            $hit = mb_strpos($text, $m[1]) !== false;
        }
        if ($hit && ($best === null || mb_strlen($name) > mb_strlen($known[$best]))) {
            $best = $id;
        }
    }
    return $best ?? ($known ? null : ($ref ?: null));
}

/** 一條路線的成員軌道依序接起來（方向不一定一致，接不上就另起一段） */
function osm_chain_ways(array $ways): array
{
    $key = fn($p) => sprintf('%.6f,%.6f', $p[0], $p[1]);
    $chains = [];
    $cur = [];
    foreach ($ways as $w) {
        if (count($w) < 2) {
            continue;
        }
        if (!$cur) {
            $cur = $w;
            continue;
        }
        $end = $key($cur[count($cur) - 1]);
        $start = $key($cur[0]);
        if ($key($w[0]) === $end) {
            $cur = array_merge($cur, array_slice($w, 1));
        } elseif ($key($w[count($w) - 1]) === $end) {
            $cur = array_merge($cur, array_slice(array_reverse($w), 1));
        } elseif ($key($w[count($w) - 1]) === $start) {
            $cur = array_merge($w, array_slice($cur, 1));
        } elseif ($key($w[0]) === $start) {
            $cur = array_merge(array_reverse($w), array_slice($cur, 1));
        } else {
            $chains[] = $cur;
            $cur = $w;
        }
    }
    if ($cur) {
        $chains[] = $cur;
    }
    return $chains;
}

/** Overpass 回應 → TDX Shape 格式 */
function osm_parse_routes(string $op, array $data): array
{
    [, $pattern] = OSM_METRO[$op];
    $out = [];
    $seen = [];
    foreach ($data['elements'] ?? [] as $rel) {
        $tags = $rel['tags'] ?? [];
        $text = implode(' ', [$tags['network'] ?? '', $tags['operator'] ?? '', $tags['name'] ?? '', $tags['name:en'] ?? '']);
        if (!preg_match($pattern, $text)) {
            continue;
        }
        $line = osm_line_id($op, $tags) ?? '?';  // 名稱對不上的先留著，之後用車站位置判斷是哪一條線
        $ways = [];
        foreach ($rel['members'] ?? [] as $m) {
            if (($m['type'] ?? '') === 'way' && in_array($m['role'] ?? '', ['', 'forward', 'backward'], true) && !empty($m['geometry'])) {
                $ways[] = array_map(fn($g) => [round((float) $g['lon'], 6), round((float) $g['lat'], 6)], $m['geometry']);
            }
        }
        foreach (osm_chain_ways($ways) as $chain) {
            $wkt = 'LINESTRING(' . implode(', ', array_map(fn($p) => "{$p[0]} {$p[1]}", $chain)) . ')';
            if (isset($seen[$wkt])) {
                continue;
            }
            $seen[$wkt] = true;
            $out[] = ['LineID' => $line, 'Geometry' => $wkt, 'source' => 'osm'];
        }
    }
    return $out;
}

/** 某個系統的 OSM 軌道形狀（抓不到就回傳空陣列，改用 TDX） */
function metro_osm_shapes(string $op): array
{
    if (!OSM_SHAPES || !isset(OSM_METRO[$op])) {
        return [];
    }
    try {
        return cache_get("osm:metro:$op", MONTH, function () use ($op) {
            $res = http_request(OVERPASS_URL, ['method' => 'POST', 'timeout' => 100,
                'headers' => ['Content-Type: application/x-www-form-urlencoded', 'User-Agent: tse-tshia-te-too (NTU WebGIS course project)'],
                'body' => http_build_query(['data' => osm_query($op)])]);
            if ($res['status'] !== 200) {
                throw new AppError("OpenStreetMap 回應錯誤（{$res['status']}）", 502);
            }
            $shapes = osm_assign_lines($op, osm_parse_routes($op, json_decode($res['body'], true) ?: []));
            if (!$shapes) {
                throw new AppError('OpenStreetMap 沒有這個系統的路線', 502);
            }
            return $shapes;
        }, ['error_ttl' => DAY]);
    } catch (AppError $e) {
        error_log("OSM 路線形狀（{$op}）：" . $e->getMessage());
        return [];
    }
}

/** 點到折線的最短距離（公尺，平面近似） */
function osm_point_line_m(array $p, array $line): float
{
    $k = 111320 * cos(deg2rad($p[1]));
    $best = INF;
    for ($i = 1; $i < count($line); $i++) {
        $ax = ($line[$i - 1][0] - $p[0]) * $k; $ay = ($line[$i - 1][1] - $p[1]) * 110540;
        $bx = ($line[$i][0] - $p[0]) * $k; $by = ($line[$i][1] - $p[1]) * 110540;
        $dx = $bx - $ax; $dy = $by - $ay;
        $len = $dx * $dx + $dy * $dy;
        $t = $len > 0 ? max(0, min(1, -($ax * $dx + $ay * $dy) / $len)) : 0;
        $best = min($best, hypot($ax + $t * $dx, $ay + $t * $dy));
    }
    return $best;
}

/** 名稱對不上的 OSM 路線：看哪一條線的車站最多落在它旁邊（150 公尺內），就算那條線；都不像就丟掉 */
function osm_assign_lines(string $op, array $shapes): array
{
    if (!array_filter($shapes, fn($s) => $s['LineID'] === '?')) {
        return $shapes;
    }
    $pos = [];
    foreach (tdx_optional("v2/Rail/Metro/Station/$op", MONTH) as $st) {
        if (isset($st['StationID'], $st['StationPosition']['PositionLon'])) {
            $pos[$st['StationID']] = [(float) $st['StationPosition']['PositionLon'], (float) $st['StationPosition']['PositionLat']];
        }
    }
    $lines = [];
    foreach (tdx_optional("v2/Rail/Metro/StationOfLine/$op", MONTH) as $l) {
        foreach ($l['Stations'] ?? [] as $st) {
            if (isset($pos[$st['StationID'] ?? ''])) {
                $lines[(string) ($l['LineID'] ?? $l['LineNo'] ?? '')][] = $pos[$st['StationID']];
            }
        }
    }
    $out = [];
    foreach ($shapes as $s) {
        if ($s['LineID'] !== '?') {
            $out[] = $s;
            continue;
        }
        $geom = parse_wkt_lines($s['Geometry'])[0] ?? [];
        $best = null;
        $bestN = 1;
        foreach ($lines as $id => $pts) {
            $n = count(array_filter($pts, fn($p) => osm_point_line_m($p, $geom) < 150));
            if ($n > $bestN) {
                [$best, $bestN] = [$id, $n];
            }
        }
        if ($best !== null && $best !== '') {
            $out[] = ['LineID' => $best] + $s;
        }
    }
    return $out;
}

/** OSM 的形狀加上 TDX 的：OSM 沒有的線（例如只對到綠山線、沒對到藍海線）用 TDX 補 */
function metro_merge_shapes(array $osm, array $tdx): array
{
    if (!$osm) {
        return $tdx;
    }
    $have = array_flip(array_column($osm, 'LineID'));
    foreach ($tdx as $s) {
        $id = (string) ($s['LineID'] ?? $s['LineNo'] ?? '');
        if (!isset($have[$id])) {
            $osm[] = $s;
        }
    }
    return $osm;
}

/** 畫地圖用：OSM 優先，缺的線用 TDX 的路線形狀補 */
function metro_shapes(string $op): array
{
    return metro_merge_shapes(metro_osm_shapes($op), tdx_optional("v2/Rail/Metro/Shape/$op", MONTH));
}
