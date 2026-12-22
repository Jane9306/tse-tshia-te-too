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
    $errors = [];
    foreach (array_unique($paths) as $p) {
        try {
            $data = tdx_cached($p, $ttl, ['error_ttl' => 6 * 3600]);
            state_write('ship', array_merge(state_read('ship'), [$memo => $p, "error_$memo" => null]));
            return $data;
        } catch (AppError $e) {
            $last = $e;
            $errors[] = "{$p}：" . $e->getMessage();
            if (!in_array($e->status, [400, 404], true)) {  // 額度用完、連不上：不是網址的問題，別再試下一個網址浪費額度
                break;
            }
        }
    }
    // 全部失敗：記下每個網址的錯誤，後台「外部資料」看得到
    state_write('ship', array_merge(state_read('ship'), ["error_$memo" => implode('｜', $errors ?? []), "error_{$memo}_at" => time()]));
    throw $last ?? new AppError('TDX 沒有航運資料', 404);
}

/** 後台用：航運資料用哪個網址、最後一次錯誤 */
function ship_status(): array
{
    $st = state_read('ship');
    $out = [];
    foreach (['schedule' => '渡輪船班', 'position' => '船舶位置'] as $memo => $label) {
        $out[] = ['label' => $label, 'path' => $st[$memo] ?? null, 'error' => $st["error_$memo"] ?? null,
            'error_at' => isset($st["error_{$memo}_at"]) ? iso_time((new DateTimeImmutable('@' . $st["error_{$memo}_at"]))->setTimezone(new DateTimeZone('Asia/Taipei'))) : null];
    }
    return $out;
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

// MMSI 前三碼（MID）→ 船籍
const SHIP_FLAGS = [
    '416' => '臺灣', '412' => '中國', '413' => '中國', '414' => '中國', '477' => '香港', '453' => '澳門', '431' => '日本', '432' => '日本',
    '440' => '韓國', '441' => '韓國', '563' => '新加坡', '564' => '新加坡', '565' => '新加坡', '566' => '新加坡', '533' => '馬來西亞',
    '548' => '菲律賓', '574' => '越南', '525' => '印尼', '567' => '泰國', '351' => '巴拿馬', '352' => '巴拿馬', '353' => '巴拿馬',
    '354' => '巴拿馬', '355' => '巴拿馬', '356' => '巴拿馬', '357' => '巴拿馬', '370' => '巴拿馬', '371' => '巴拿馬', '372' => '巴拿馬',
    '373' => '巴拿馬', '636' => '賴比瑞亞', '637' => '賴比瑞亞', '538' => '馬紹爾群島', '209' => '賽普勒斯', '210' => '賽普勒斯',
    '215' => '馬爾他', '229' => '馬爾他', '248' => '馬爾他', '249' => '馬爾他', '256' => '馬爾他', '308' => '巴哈馬', '309' => '巴哈馬',
    '311' => '巴哈馬', '235' => '英國', '232' => '英國', '338' => '美國', '366' => '美國', '367' => '美國', '368' => '美國', '369' => '美國',
    '503' => '澳洲', '271' => '土耳其', '244' => '荷蘭', '211' => '德國', '218' => '德國', '226' => '法國', '227' => '法國', '228' => '法國',
    '257' => '挪威', '258' => '挪威', '259' => '挪威', '219' => '丹麥', '220' => '丹麥', '273' => '俄羅斯', '419' => '印度',
];

/** AIS 船舶種類代碼 → [中文, 分類]；分類：passenger 客船、cargo 貨輪、tanker 油輪、fishing 漁船、service 工作船、other */
function ship_type($v): array
{
    if ($v === null || $v === '') {
        return [null, 'other'];
    }
    if (!is_numeric($v)) {
        $t = zh($v) ?: (string) $v;
        $kind = preg_match('/客|旅|渡|交通船|passenger|ferry/iu', $t) ? 'passenger' : (preg_match('/漁|fish/iu', $t) ? 'fishing'
            : (preg_match('/油|tanker/iu', $t) ? 'tanker' : (preg_match('/貨|cargo|container/iu', $t) ? 'cargo' : 'other')));
        return [$t, $kind];
    }
    $c = (int) $v;
    return match (true) {
        $c === 30 => ['漁船', 'fishing'],
        $c >= 31 && $c <= 32, $c === 52 => ['拖船', 'service'],
        $c === 33 => ['挖泥船', 'service'],
        $c === 35 => ['軍艦', 'other'],
        $c === 36 => ['帆船', 'other'],
        $c === 37 => ['遊艇', 'other'],
        $c >= 40 && $c <= 49 => ['高速船', 'passenger'],
        $c === 50 => ['引水船', 'service'],
        $c === 51 => ['搜救船', 'service'],
        $c === 53 => ['港勤船', 'service'],
        $c === 55 => ['海巡、執法船', 'service'],
        $c >= 60 && $c <= 69 => ['客船', 'passenger'],
        $c >= 70 && $c <= 79 => ['貨輪', 'cargo'],
        $c >= 80 && $c <= 89 => ['油輪', 'tanker'],
        default => [null, 'other'],
    };
}

/** AIS 航行狀態代碼 → 中文 */
function ship_status_text($v): ?string
{
    if ($v === null || $v === '') {
        return null;
    }
    if (!is_numeric($v)) {
        return zh($v) ?: (string) $v;
    }
    return [0 => '航行中', 1 => '下錨', 2 => '失去操控', 3 => '操縱受限', 4 => '吃水受限', 5 => '靠泊', 6 => '擱淺', 7 => '捕魚中',
        8 => '帆船航行中'][(int) $v] ?? null;
}

/** 一艘船的資料（TDX 欄位名稱各版本不同，多認幾種；認不得的欄位放 extra，面板會列出來） */
function parse_vessel(array $v): ?array
{
    $lat = ship_get($v, 'VesselPosition.PositionLat', 'Position.PositionLat', 'PositionLat', 'Lat');
    $lon = ship_get($v, 'VesselPosition.PositionLon', 'Position.PositionLon', 'PositionLon', 'Lon');
    if (!is_numeric($lat) || !is_numeric($lon)) {
        return null;
    }
    $mmsi = (string) (ship_get($v, 'MMSI', 'VesselID', 'ShipID') ?? '');
    $kn = ship_get($v, 'SOG', 'Speed', 'SpeedOverGround');
    $kn = is_numeric($kn) && $kn < 102.2 ? round((float) $kn, 1) : null;  // 102.3 是「沒有資料」
    $heading = ship_get($v, 'Heading', 'TrueHeading');
    $heading = is_numeric($heading) && $heading < 360 ? (int) $heading : null;  // 511 是「沒有資料」
    $course = ship_get($v, 'COG', 'CourseOverGround', 'Course');
    $course = is_numeric($course) && $course < 360 ? round((float) $course) : null;
    [$type, $kind] = ship_type(ship_get($v, 'VesselType', 'ShipType', 'ShipTypeCode', 'VesselTypeName', 'ShipTypeName'));
    $used = ['VesselPosition', 'Position', 'PositionLat', 'PositionLon', 'Lat', 'Lon', 'MMSI', 'VesselID', 'ShipID', 'SOG', 'Speed',
        'SpeedOverGround', 'Heading', 'TrueHeading', 'COG', 'CourseOverGround', 'Course', 'VesselType', 'ShipType', 'ShipTypeCode',
        'VesselTypeName', 'ShipTypeName', 'VesselName', 'ShipName', 'IMO', 'IMONumber', 'CallSign', 'NavigationalStatus', 'NavStatus',
        'NavigationStatus', 'Destination', 'ETA', 'Length', 'ShipLength', 'Width', 'Breadth', 'ShipWidth', 'Draught', 'Draft', 'RouteName',
        'RouteID', 'OperatorName', 'GPSTime', 'UpdateTime', 'SrcUpdateTime', 'UpdateInterval'];
    $extra = [];
    foreach ($v as $k => $x) {
        if (in_array($k, $used, true) || count($extra) >= 12) {
            continue;
        }
        if (is_array($x)) {
            $x = zh($x) ?: json_encode($x, JSON_UNESCAPED_UNICODE);
        }
        if ($x !== null && $x !== '' && mb_strlen((string) $x) <= 80) {
            $extra[$k] = (string) $x;
        }
    }
    $name = zh(ship_get($v, 'VesselName', 'ShipName'));
    return point_feature((float) $lon, (float) $lat, [
        'mmsi' => $mmsi, 'name' => $name, 'name_en' => en(ship_get($v, 'VesselName', 'ShipName')),
        'flag' => SHIP_FLAGS[substr($mmsi, 0, 3)] ?? null, 'imo' => ship_get($v, 'IMO', 'IMONumber'), 'callsign' => ship_get($v, 'CallSign'),
        'type' => $type, 'kind' => $kind, 'status' => ship_status_text(ship_get($v, 'NavigationalStatus', 'NavStatus', 'NavigationStatus')),
        'speed_kn' => $kn, 'speed' => $kn === null ? null : (int) round($kn * 1.852), 'heading' => $heading ?? $course, 'course' => $course,
        'moving' => $kn !== null && $kn >= 0.5,
        'destination' => zh(ship_get($v, 'Destination')) ?: null, 'eta' => ship_get($v, 'ETA'),
        'length' => ship_get($v, 'Length', 'ShipLength'), 'width' => ship_get($v, 'Width', 'Breadth', 'ShipWidth'),
        'draught' => ship_get($v, 'Draught', 'Draft'),
        'route' => zh(ship_get($v, 'RouteName')) ?: null, 'operator' => zh(ship_get($v, 'OperatorName')) ?: null,
        'time' => ship_get($v, 'GPSTime', 'UpdateTime', 'SrcUpdateTime'), 'extra' => $extra,
    ]);
}

/** 船舶即時位置 */
function ship_positions(): array
{
    return cache_get('ships', 120, function () {
        $raw = ship_try(SHIP_POSITION_PATHS, 120, 'position');
        $features = array_values(array_filter(array_map('parse_vessel', unwrap($raw))));
        return collection($features);
    }, ['error_ttl' => 600, 'max_stale' => 900]);
}
