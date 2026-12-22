<?php
// 步行導航：沿著人行道、巷弄走的路線（OpenStreetMap 的 OSRM 步行路徑規劃），算不到就用直線距離估算
require_once __DIR__ . '/legshape.php';

const WALK_ROUTE_SPEED = 1.2;    // 公尺／秒（約每分鐘 72 公尺，一般人走路的速度）
const WALK_MAX_KM = 30;          // 超過 30 公里就不提供步行

/** 兩點之間的步行路線：[distance 公尺, duration 秒, line [[lon,lat],...], source osrm|estimate] */
function walk_route(array $o, array $d): array
{
    $from = [$o[1], $o[0]];
    $to = [$d[1], $d[0]];
    $url = ROUTING_BASE . '/' . ROUTING_PROFILE['walk'] . '/route/v1/driving/' . sprintf('%.6f,%.6f;%.6f,%.6f', $from[0], $from[1], $to[0], $to[1])
        . '?overview=full&geometries=geojson';
    try {
        $r = cache_get('walk:' . md5($url), MONTH, function () use ($url) {
            $res = http_request($url, ['timeout' => 15, 'headers' => ['User-Agent: tse-tshia-te-too (NTU WebGIS course project)']]);
            $j = json_decode($res['body'], true) ?: [];
            $route = $j['routes'][0] ?? null;
            if ($res['status'] !== 200 || !$route || empty($route['geometry']['coordinates'])) {
                throw new AppError('步行路徑規劃沒有結果', 502);
            }
            return ['distance' => (int) round((float) $route['distance']),
                'line' => array_map(fn($c) => [round($c[0], 6), round($c[1], 6)], $route['geometry']['coordinates'])];
        }, ['error_ttl' => 600]);
        // 時間用自己的步行速度算（OSRM 的步行速度偏快）
        return $r + ['duration' => (int) round($r['distance'] / WALK_ROUTE_SPEED), 'source' => 'osrm'];
    } catch (AppError $e) {
        $straight = distance_m($o[0], $o[1], $d[0], $d[1]);
        $dist = (int) round($straight * 1.3);  // 實際要繞路，大約多走三成
        return ['distance' => $dist, 'duration' => (int) round($dist / WALK_ROUTE_SPEED), 'line' => [$from, $to], 'source' => 'estimate'];
    }
}

/** 包成跟大眾運輸方案一樣格式的「全程步行」方案；太遠回傳 null */
function walk_journey(array $o, array $d, ?DateTimeImmutable $when, bool $arriveBy, string $fromName = '', string $toName = ''): ?array
{
    if (distance_m($o[0], $o[1], $d[0], $d[1]) > WALK_MAX_KM * 1000) {
        return null;
    }
    $w = walk_route($o, $d);
    $now = now_taipei();
    $t = $when ?? $now;
    $depart = $arriveBy ? $t->modify("-{$w['duration']} seconds") : $t;
    $arrive = $depart->modify("+{$w['duration']} seconds");
    $leg = ['mode' => 'walk', 'line' => '', 'name' => '', 'headsign' => '', 'operator' => '', 'color' => null,
        'from' => ['name' => $fromName ?: '出發地', 'lat' => $o[0], 'lon' => $o[1], 'time' => iso_time($depart)],
        'to' => ['name' => $toName ?: '目的地', 'lat' => $d[0], 'lon' => $d[1], 'time' => iso_time($arrive)],
        'duration' => $w['duration'], 'distance' => $w['distance'], 'stops' => null, 'fare' => null, 'geometry' => $w['line'],
        'shaped' => $w['source'] === 'osrm'];
    return ['id' => 'walk-' . substr(md5(json_encode([$o, $d])), 0, 8), 'rank' => 0, 'depart' => iso_time($depart), 'arrive' => iso_time($arrive),
        'duration' => $w['duration'], 'transfers' => 0, 'walk_m' => $w['distance'], 'fare' => null, 'fare_partial' => false,
        'modes' => [], 'legs' => [$leg], 'source' => 'walk', 'estimated' => $w['source'] !== 'osrm'];
}
