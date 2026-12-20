<?php
// 路線規劃每一段的實際形狀（TDX 旅運規劃只給上下車站，畫出來是直線）：
//   公車：TDX 公車路線形狀，沿著上車站 → 沿途各站 → 下車站切出這一段；沒有形狀就用 OSRM 沿道路接起各站
//   臺鐵、高鐵：鐵路形狀；捷運、輕軌：OpenStreetMap 的軌道
//   步行、自行車：OSRM 路徑規劃（OpenStreetMap 道路）
// 算好的形狀存檔 30 天
require_once __DIR__ . '/sheets.php';
require_once __DIR__ . '/rail.php';

define('ROUTING_BASE', rtrim(env('ROUTING_BASE', 'https://routing.openstreetmap.de'), '/'));
const ROUTING_PROFILE = ['walk' => 'routed-foot', 'bike' => 'routed-bike', 'car' => 'routed-car'];

// 縣市中心（找「這一段在哪個縣市」用）
const CITY_CENTERS = [
    'Taipei' => [25.0418, 121.5435], 'NewTaipei' => [25.012, 121.465], 'Keelung' => [25.1283, 121.7419], 'Taoyuan' => [24.9937, 121.301],
    'Hsinchu' => [24.8039, 120.9647], 'HsinchuCounty' => [24.8387, 121.0177], 'MiaoliCounty' => [24.5602, 120.8214], 'Taichung' => [24.1477, 120.6736],
    'ChanghuaCounty' => [24.0518, 120.5161], 'NantouCounty' => [23.9609, 120.9719], 'YunlinCounty' => [23.7092, 120.4313], 'Chiayi' => [23.4801, 120.4491],
    'ChiayiCounty' => [23.4518, 120.2555], 'Tainan' => [22.9997, 120.227], 'Kaohsiung' => [22.6273, 120.3014], 'PingtungCounty' => [22.5519, 120.5487],
    'YilanCounty' => [24.7021, 121.7378], 'HualienCounty' => [23.9871, 121.6015], 'TaitungCounty' => [22.7583, 121.1444],
    'PenghuCounty' => [23.5711, 119.5793], 'KinmenCounty' => [24.4327, 118.3171], 'LienchiangCounty' => [26.1608, 119.9517],
];

function nearest_city(float $lat, float $lon): string
{
    $best = 'Taipei';
    $bestD = INF;
    foreach (CITY_CENTERS as $c => [$clat, $clon]) {
        $d = ($clat - $lat) ** 2 + (($clon - $lon) * cos(deg2rad($lat))) ** 2;
        if ($d < $bestD) {
            [$best, $bestD] = [$c, $d];
        }
    }
    return $best;
}

/** OSRM 路徑：經過這些點（最多 25 個）沿道路的折線；失敗回傳 null */
function osrm_route(string $profile, array $pts): ?array
{
    if (count($pts) < 2) {
        return null;
    }
    if (count($pts) > 25) {  // 點太多：平均抽樣，頭尾保留
        $step = (count($pts) - 1) / 24;
        $pts = array_map(fn($i) => $pts[(int) round($i * $step)], range(0, 24));
    }
    $coords = implode(';', array_map(fn($p) => sprintf('%.6f,%.6f', $p[0], $p[1]), $pts));
    $url = ROUTING_BASE . '/' . ROUTING_PROFILE[$profile] . "/route/v1/driving/$coords?overview=full&geometries=geojson";
    try {
        return cache_get('osrm:' . md5($url), MONTH, function () use ($url) {
            $res = http_request($url, ['timeout' => 15, 'headers' => ['User-Agent: tse-tshia-te-too (NTU WebGIS course project)']]);
            $d = json_decode($res['body'], true) ?: [];
            $line = $d['routes'][0]['geometry']['coordinates'] ?? null;
            if ($res['status'] !== 200 || !$line) {
                throw new AppError('路徑規劃沒有結果', 502);
            }
            return array_map(fn($c) => [round($c[0], 6), round($c[1], 6)], $line);
        }, ['error_ttl' => DAY]);
    } catch (AppError $e) {
        return null;
    }
}

/** 沿著軌道或路線形狀，把各站依序接起來；回傳 [折線, 對到形狀的段數比例] */
function chain_on(TrackSnapper $snap, array $pts): array
{
    $out = [];
    $ok = 0;
    for ($i = 1; $i < count($pts); $i++) {
        $a = $pts[$i - 1];
        $b = $pts[$i];
        $seg = $snap->path($a, $b);
        if (count($seg) > 2 || ($a != $b && $snap->length($a, $b) != flat_distance($a, $b) * 1.1)) {
            $ok++;
        }
        $seg = array_merge([$a], $seg, [$b]);  // 頭尾接到車站本身
        if ($out) {
            array_shift($seg);
        }
        $out = array_merge($out, $seg);
    }
    return [$out, count($pts) > 1 ? $ok / (count($pts) - 1) : 0];
}

function leg_points(array $leg): array
{
    $pts = [[(float) $leg['from']['lon'], (float) $leg['from']['lat']]];
    foreach ($leg['via'] ?? [] as $v) {
        if (isset($v['lat'], $v['lon']) && is_numeric($v['lat'])) {
            $pts[] = [(float) $v['lon'], (float) $v['lat']];
        }
    }
    $pts[] = [(float) $leg['to']['lon'], (float) $leg['to']['lat']];
    return $pts;
}

/** 公車：TDX 路線形狀（市區公車或公路客運），對不上就沿道路接起各站 */
function bus_leg_shape(array $leg, array $pts): ?array
{
    $route = trim(preg_split('/[\s(（]/u', (string) ($leg['line'] ?? ''))[0] ?? '');
    if ($route !== '') {
        $cities = array_values(array_unique([nearest_city($pts[0][1], $pts[0][0]), nearest_city(end($pts)[1], end($pts)[0])]));
        $cities = preg_match('/^\d{4}/', $route) ? array_merge([INTERCITY], $cities) : array_merge($cities, [INTERCITY]);
        foreach ($cities as $city) {
            try {
                $raw = unwrap(tdx_cached(bus_path('Shape', $city, $route), MONTH, ['error_ttl' => DAY]));
            } catch (AppError $e) {
                continue;
            }
            $lines = [];
            foreach ($raw as $s) {
                if (zh($s['RouteName'] ?? null) === $route || ($s['RouteName']['Zh_tw'] ?? null) === null) {
                    foreach (parse_wkt_lines($s['Geometry'] ?? null) as $l) {
                        $lines[] = $l;
                    }
                }
            }
            if ($lines) {
                [$line, $ratio] = chain_on(new TrackSnapper($lines), $pts);
                if ($ratio >= 0.6) {
                    return $line;
                }
            }
        }
    }
    return osrm_route('car', $pts);
}

function rail_leg_shape(string $system, array $pts): ?array
{
    try {
        $model = rail_model($system);
    } catch (AppError $e) {
        return null;
    }
    [$line, $ratio] = chain_on($model['snapper'], $pts);
    return $ratio >= 0.5 ? $line : null;
}

function metro_leg_shape(array $pts): ?array
{
    $lines = [];
    foreach (metro_operators_for(nearest_city($pts[0][1], $pts[0][0])) as $op) {
        try {
            foreach (metro_shapes($op) as $s) {
                foreach (parse_wkt_lines($s['Geometry'] ?? null) as $l) {
                    $lines[] = $l;
                }
            }
        } catch (AppError $e) {
        }
    }
    if (!$lines) {
        return null;
    }
    [$line, $ratio] = chain_on(new TrackSnapper($lines), $pts);
    return $ratio >= 0.5 ? $line : null;
}

/** 一段的形狀；算不出來回傳 null（前端保留原本的折線） */
function leg_shape(array $leg): ?array
{
    if (!isset($leg['from']['lat'], $leg['to']['lat']) || !is_numeric($leg['from']['lat']) || !is_numeric($leg['to']['lat'])) {
        return null;
    }
    $mode = (string) ($leg['mode'] ?? '');
    $pts = leg_points($leg);
    if (flat_distance($pts[0], end($pts)) < 30) {
        return null;
    }
    $key = 'legshape:' . md5(json_encode([$mode, $leg['line'] ?? '', array_map(fn($p) => [round($p[0], 5), round($p[1], 5)], $pts)]));
    $hit = cache_peek($key, MONTH);
    if ($hit !== null) {
        return $hit['line'];
    }
    $line = match (true) {
        $mode === 'walk' => osrm_route('walk', [$pts[0], end($pts)]),
        $mode === 'bike' => osrm_route('bike', [$pts[0], end($pts)]),
        $mode === 'bus' => bus_leg_shape($leg, $pts),
        $mode === 'tra' || $mode === 'thsr' => rail_leg_shape($mode, $pts),
        $mode === 'metro' || $mode === 'lightrail' => metro_leg_shape($pts),
        default => null,
    };
    if ($line) {  // 算不出來的不存（可能只是暫時連不上）
        cache_put($key, ['line' => $line]);
    }
    return $line;
}
