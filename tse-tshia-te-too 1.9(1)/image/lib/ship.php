<?php
// 國內航運：港口（TDX v3/Ship/Port）、今天的船班、船舶即時位置。
// TDX 航運資料的網址、欄位各版本不太一樣，這裡依序試幾個可能的網址，欄位也盡量多認幾種寫法。
const SHIP_SCHEDULE_PATHS = ['v3/Ship/DailySchedule/Domestic', 'v3/Ship/DailySchedule', 'v3/Ship/GeneralSchedule/Domestic'];
const SHIP_POSITION_PATHS = ['v3/Ship/LivePosition', 'v3/Ship/LivePosition/Domestic'];

/** 依序試幾個網址，回傳第一個有資料的（記住哪個可以用） */
function ship_try(array $paths, float $ttl, string $memo)
{
    $known = state_read('ship')[$memo] ?? null;
    if ($known) {
        array_unshift($paths, $known);
    }
    $last = null;
    foreach (array_unique($paths) as $p) {
        try {
            $data = tdx_cached($p, $ttl, ['error_ttl' => 6 * 3600]);
            state_write('ship', array_merge(state_read('ship'), [$memo => $p]));
            return $data;
        } catch (AppError $e) {
            $last = $e;
        }
    }
    throw $last ?? new AppError('TDX 沒有航運資料', 404);
}

/** 依序找第一個有值的欄位，支援 a.b 這種巢狀寫法 */
function ship_get(array $row, string ...$keys)
{
    foreach ($keys as $k) {
        $v = $row;
        foreach (explode('.', $k) as $part) {
            $v = is_array($v) && array_key_exists($part, $v) ? $v[$part] : null;
        }
        if ($v !== null && $v !== '') {
            return $v;
        }
    }
    return null;
}

function parse_ports($raw): array
{
    $out = [];
    foreach (unwrap($raw) as $p) {
        $lat = ship_get($p, 'PortPosition.PositionLat', 'Position.PositionLat', 'PositionLat');
        $lon = ship_get($p, 'PortPosition.PositionLon', 'Position.PositionLon', 'PositionLon');
        $id = (string) ship_get($p, 'PortID', 'PortCode', 'ID');
        if (!$id || !is_numeric($lat) || !is_numeric($lon) || $lat < 21 || $lat > 27 || $lon < 118.2 || $lon > 123) {
            continue;  // 只要臺灣附近的港口
        }
        $name = zh(ship_get($p, 'PortName')) ?: $id;
        $out[] = ['terminal_id' => "port:$id", 'kind' => 'ferry', 'name_zh' => $name, 'name_en' => en(ship_get($p, 'PortName')),
            'search' => normalize($name), 'city' => (string) (ship_get($p, 'City', 'LocationCityCode') ?? ''), 'lat' => (float) $lat, 'lng' => (float) $lon];
    }
    return $out;
}

/** 今天從某港口出發的船班：[['time', 'to', 'route', 'operator', 'arrive']] */
function port_board(string $portId): array
{
    try {
        $raw = ship_try(SHIP_SCHEDULE_PATHS, 1800, 'schedule');
    } catch (AppError $e) {
        return ['error' => $e->getMessage(), 'rows' => []];
    }
    $now = now_taipei()->format('H:i');
    $rows = [];
    foreach (unwrap($raw) as $s) {
        $stops = ship_get($s, 'StopTimes', 'PortStopTimes', 'Stops', 'Timetables') ?? [];
        $route = zh(ship_get($s, 'RouteName')) ?: (string) ship_get($s, 'RouteID');
        $operator = zh(ship_get($s, 'OperatorName')) ?: (string) ship_get($s, 'OperatorID');
        if ($stops && is_array($stops)) {
            foreach ($stops as $i => $st) {
                if ((string) ship_get($st, 'PortID') !== $portId || $i === count($stops) - 1) {
                    continue;
                }
                $last = end($stops);
                $rows[] = ['time' => substr((string) ship_get($st, 'DepartureTime', 'ArrivalTime'), 0, 5), 'to' => zh(ship_get($last, 'PortName')) ?: (string) ship_get($last, 'PortID'),
                    'arrive' => substr((string) ship_get($last, 'ArrivalTime', 'DepartureTime'), 0, 5), 'route' => $route, 'operator' => $operator];
            }
        } elseif ((string) ship_get($s, 'DeparturePortID', 'OriginPortID') === $portId) {
            $rows[] = ['time' => substr((string) ship_get($s, 'DepartureTime'), -8, 5), 'to' => zh(ship_get($s, 'ArrivalPortName', 'DestinationPortName')) ?: '',
                'arrive' => substr((string) ship_get($s, 'ArrivalTime'), -8, 5), 'route' => $route, 'operator' => $operator];
        }
    }
    usort($rows, fn($a, $b) => $a['time'] <=> $b['time']);
    $upcoming = array_values(array_filter($rows, fn($r) => $r['time'] >= $now));
    return ['rows' => array_slice($upcoming ?: $rows, 0, 20)];
}

/** 船舶即時位置 */
function ship_positions(): array
{
    return cache_get('ships', 120, function () {
        $features = [];
        foreach (unwrap(ship_try(SHIP_POSITION_PATHS, 120, 'position')) as $v) {
            $lat = ship_get($v, 'VesselPosition.PositionLat', 'Position.PositionLat', 'PositionLat', 'Lat');
            $lon = ship_get($v, 'VesselPosition.PositionLon', 'Position.PositionLon', 'PositionLon', 'Lon');
            if (!is_numeric($lat) || !is_numeric($lon)) {
                continue;
            }
            $features[] = point_feature((float) $lon, (float) $lat, ['name' => zh(ship_get($v, 'VesselName', 'ShipName')) ?: (string) ship_get($v, 'MMSI', 'VesselID'),
                'speed' => is_numeric($sp = ship_get($v, 'Speed', 'SOG')) ? round($sp * 1.852) : null,
                'heading' => ship_get($v, 'Heading', 'COG'), 'route' => zh(ship_get($v, 'RouteName')), 'time' => ship_get($v, 'GPSTime', 'UpdateTime')]);
        }
        return collection($features);
    }, ['error_ttl' => 600, 'max_stale' => 900]);
}
