<?php
// 使用者自訂路線（一段一段自己組，存進資料庫給附近的人參考）
//   GET  ?action=metro_lines[&lat&lon]            捷運、輕軌路線
//   GET  ?action=bus_search&q=307                  公車路線
//   GET  ?action=bus_stops&route_id=TPE10132       公車兩個方向的站牌
//   GET  ?action=metro_stations&line_id=TRTC-G     捷運某條線的車站
//   GET  ?action=bikes&lat&lon 或 &q=公館           YouBike 站
//   GET  ?action=rail_stations&system=tra|thsr&q=  或 &lat&lon   臺鐵、高鐵車站
//   GET  ?action=stop_routes&q=站名 或 &lat&lon    從站牌找經過的公車、客運
//   GET  ?action=get&id=…&from=lat,lon&to=lat,lon  一條路線 → 方案（給分享、導航）
//   POST {action: preview|save, from, to, legs, when?, arrive?, session?}
//   POST {action: used, id}、{action: delete, id, session}
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once LIB_DIR . '/custom_routes.php';
require_once LIB_DIR . '/legshape.php';
require_once LIB_DIR . '/hints.php';

function custom_hinted(array $j, array $o, array $d): array
{
    $list = [$j];
    journeys_add_hints($list, $o, $d);
    require_once LIB_DIR . '/fares.php';
    try {
        journeys_add_metro_fares($list);
    } catch (Throwable $e) {
    }
    return $list[0];
}

function custom_when($when, bool $arrive): int
{
    if (is_string($when) && $when !== '') {
        try {
            return (new DateTimeImmutable($when, new DateTimeZone('Asia/Taipei')))->getTimestamp();
        } catch (Exception $e) {
            throw new AppError('時間格式不對', 400);
        }
    }
    return now_taipei()->getTimestamp();
}

function custom_latlon_param(string $name, string $label): array
{
    $v = (string) param($name, '');
    if (!preg_match('/^\s*(-?\d+(\.\d+)?)\s*,\s*(-?\d+(\.\d+)?)\s*$/', $v, $m)) {
        throw new AppError("要給 {$name}（{$label}的緯度,經度）", 400);
    }
    return custom_point(['lat' => $m[1], 'lon' => $m[3], 'name' => param($name . '_name', $label)], $label);
}

run_api(function () {
    if (!db()) {
        throw new AppError('資料庫還沒連上，自訂路線暫時不能用', 503);
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'POST') {
        $b = json_body();
        $action = (string) ($b['action'] ?? '');
        if ($action === 'used') {
            return ['ok' => custom_mark_used((string) ($b['id'] ?? ''))];
        }
        if ($action === 'delete') {
            return ['ok' => custom_delete_own((string) ($b['id'] ?? ''), (string) ($b['session'] ?? ''))];
        }
        if (!in_array($action, ['preview', 'save'], true)) {
            throw new AppError('不認得的動作', 400);
        }
        $o = custom_point(is_array($b['from'] ?? null) ? $b['from'] : [], '出發地');
        $d = custom_point(is_array($b['to'] ?? null) ? $b['to'] : [], '目的地');
        $legs = custom_resolve_legs(is_array($b['legs'] ?? null) ? $b['legs'] : []);
        $arrive = !empty($b['arrive']);
        $t = custom_when($b['when'] ?? null, $arrive);
        if ($action === 'preview') {
            return ['journey' => custom_hinted(custom_journey(['id' => 'preview', 'legs' => $legs], $o, $d, $t, $arrive), $o, $d)];
        }
        $saved = custom_save($o, $d, $legs, (string) ($b['session'] ?? ''));
        $route = custom_load($saved['id'], true) ?? ['id' => $saved['id'], 'legs' => $legs];
        return $saved + ['journey' => custom_hinted(custom_journey($route, $o, $d, $t, $arrive), $o, $d)];
    }
    $action = (string) param('action', '');
    switch ($action) {
        case 'metro_lines':
            return ['lines' => custom_metro_lines(param_float('lat', null, 20, 27), param_float('lon', null, 117, 124))];
        case 'bus_search':
            require_once LIB_DIR . '/linesearch.php';
            $q = mb_substr(trim((string) param('q', '')), 0, 20);
            return ['routes' => $q === '' ? [] : line_search($q, null, 15)['bus']];
        case 'bus_stops':
            return custom_bus_stops((string) param('route_id', ''));
        case 'metro_stations':
            return custom_metro_stations((string) param('line_id', ''));
        case 'rail_stations':  // 臺鐵、高鐵車站：?system=tra|thsr&q= 或 &lat&lon
            $sys = param('system') === 'thsr' ? 'thsr' : 'tra';
            $q = trim((string) param('q', ''));
            return ['stations' => custom_rail_stations($sys, $q !== '' ? mb_substr($q, 0, 20) : null, param_float('lat', null, 20, 27), param_float('lon', null, 117, 124))];
        case 'stop_routes':  // 從站牌找公車：?q=站名 或 &lat&lon
            $q = trim((string) param('q', ''));
            return ['stops' => custom_stop_routes($q !== '' ? mb_substr($q, 0, 20) : null, param_float('lat', null, 20, 27), param_float('lon', null, 117, 124))];
        case 'bikes':
            $q = trim((string) param('q', ''));
            if ($q !== '') {
                return ['stations' => custom_bikes_search(mb_substr($q, 0, 20))];
            }
            $lat = param_float('lat', null, 20, 27);
            $lon = param_float('lon', null, 117, 124);
            if ($lat === null || $lon === null) {
                throw new AppError('要給 lat、lon 或 q', 400);
            }
            return ['stations' => custom_bikes_near($lat, $lon)];
        case 'get':
            $route = custom_load((string) param('id', ''));
            if (!$route) {
                throw new AppError('找不到這條自訂路線（可能已經被刪除）', 404);
            }
            $o = param('from') ? custom_latlon_param('from', '出發地') : $route['origin'];
            $d = param('to') ? custom_latlon_param('to', '目的地') : $route['dest'];
            return ['journey' => custom_hinted(custom_journey($route, $o, $d, custom_when(param('when'), param('arrive') === '1'), param('arrive') === '1'), $o, $d),
                'route' => ['id' => $route['id'], 'origin' => $route['origin'], 'dest' => $route['dest']]];
    }
    throw new AppError('不認得的動作', 400);
});
