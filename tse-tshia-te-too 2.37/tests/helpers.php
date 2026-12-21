<?php
// 測試用的小工具：比對結果、假的 TDX 回應

function check($cond, string $msg = '條件不成立'): void
{
    if (!$cond) {
        throw new Exception($msg);
    }
}

function eq($actual, $expected, string $msg = ''): void
{
    if ($actual !== $expected) {
        throw new Exception(($msg ? "{$msg}：" : '') . '得到 ' . json_encode($actual, JSON_UNESCAPED_UNICODE)
            . '，應該是 ' . json_encode($expected, JSON_UNESCAPED_UNICODE));
    }
}

/**
 * 假的網路：$routes 是「網址裡的一段 → 回應」，例如 ['v3/Rail/TRA/Station' => [...]]。
 * 回應可以是陣列（轉成 JSON）、字串（原樣），或函式 fn($url, $opt)。TDX 的 Token 自動回應。
 * 回傳一個陣列參考，記錄呼叫過哪些網址。
 */
function fake_http(array $routes): ArrayObject
{
    $calls = new ArrayObject();
    $GLOBALS['HTTP_FAKE'] = function (string $url, array $opt) use ($routes, $calls) {
        if (str_starts_with($url, TDX_TOKEN_URL)) {
            return ['status' => 200, 'headers' => [], 'body' => json_encode(['access_token' => 'T', 'expires_in' => 86400])];
        }
        $calls[] = $url;
        $path = parse_url($url, PHP_URL_PATH) ?? '';
        $best = null;
        foreach ($routes as $key => $resp) {  // 最長的那段優先（v2/Bus/Stop 和 v2/Bus/StopOfRoute 不要搞混）
            if (str_contains($url, $key) && ($best === null || strlen($key) > strlen($best))) {
                $best = $key;
            }
        }
        if ($best === null) {
            return ['status' => 404, 'headers' => [], 'body' => '{"message":"not found"}'];
        }
        $resp = $routes[$best];
        if (is_callable($resp)) {
            $resp = $resp($url, $opt);
        }
        if (is_array($resp) && isset($resp['__status'])) {
            return ['status' => $resp['__status'], 'headers' => [], 'body' => $resp['body'] ?? ''];
        }
        return ['status' => 200, 'headers' => [], 'body' => is_string($resp) ? $resp : json_encode($resp, JSON_UNESCAPED_UNICODE)];
    };
    return $calls;
}

function lonlat_pos(float $lon, float $lat): array
{
    return ['PositionLon' => $lon, 'PositionLat' => $lat];
}

/** 一個小小的臺北：臺北車站（臺鐵、高鐵、捷運 BL12、R10）、西門，公館的公車站牌和 YouBike */
function sample_tdx(): array
{
    $weekdays = ['Monday' => true, 'Tuesday' => true, 'Wednesday' => true, 'Thursday' => true, 'Friday' => true];
    return [
        'v3/Rail/TRA/Station' => ['Stations' => [
            ['StationID' => '1000', 'StationName' => ['Zh_tw' => '臺北', 'En' => 'Taipei'], 'StationPosition' => lonlat_pos(121.51698, 25.04771),
                'LocationCity' => '臺北市', 'StationClass' => '0'],
            ['StationID' => '1010', 'StationName' => ['Zh_tw' => '萬華', 'En' => 'Wanhua'], 'StationPosition' => lonlat_pos(121.49992, 25.03357),
                'LocationCity' => '臺北市', 'StationClass' => '1'],
        ]],
        'v2/Rail/THSR/Station' => [
            ['StationID' => '1000', 'StationName' => ['Zh_tw' => '台北', 'En' => 'Taipei'], 'StationPosition' => lonlat_pos(121.51681, 25.04768)],
        ],
        'v2/Rail/Metro/Station/TRTC' => [
            ['StationID' => 'BL12', 'StationName' => ['Zh_tw' => '台北車站', 'En' => 'Taipei Main Station'], 'StationPosition' => lonlat_pos(121.51703, 25.04612)],
            ['StationID' => 'R10', 'StationName' => ['Zh_tw' => '台北車站', 'En' => 'Taipei Main Station'], 'StationPosition' => lonlat_pos(121.51672, 25.04631)],
            ['StationID' => 'BL11', 'StationName' => ['Zh_tw' => '西門', 'En' => 'Ximen'], 'StationPosition' => lonlat_pos(121.50807, 25.04205)],
        ],
        'v2/Rail/Metro/StationOfLine/TRTC' => [
            ['LineID' => 'BL', 'Stations' => [['Sequence' => 1, 'StationID' => 'BL11'], ['Sequence' => 2, 'StationID' => 'BL12']]],
            ['LineID' => 'R', 'Stations' => [['Sequence' => 1, 'StationID' => 'R10']]],
        ],
        'v2/Rail/Metro/S2STravelTime/TRTC' => [
            ['LineID' => 'BL', 'RouteID' => 'BL-1', 'TravelTimes' => [['Sequence' => 1, 'FromStationID' => 'BL11', 'ToStationID' => 'BL12', 'RunTime' => 90, 'StopTime' => 25]]],
        ],
        'v2/Rail/Metro/Line/TRTC' => [
            ['LineID' => 'BL', 'LineName' => ['Zh_tw' => '板南線'], 'LineColor' => '#0070BD'],
            ['LineID' => 'R', 'LineName' => ['Zh_tw' => '淡水信義線']],
        ],
        'v2/Rail/Metro/FirstLastTimetable/TRTC' => [
            ['StationID' => 'BL12', 'LineID' => 'BL', 'DestinationStaionID' => 'BL23',
                'DestinationStationName' => ['Zh_tw' => '南港展覽館'], 'FirstTrainTime' => '06:02', 'LastTrainTime' => '24:00',
                'ServiceDay' => $weekdays],
        ],
        'v2/Rail/Metro/LineTransfer/TRTC' => [['FromStationID' => 'BL12', 'ToStationID' => 'R10', 'TransferTime' => 3]],
        'v2/Rail/Metro/StationExit/TRTC' => [
            ['StationID' => 'BL12', 'ExitID' => 'M3', 'ExitName' => ['Zh_tw' => 'M3出口'], 'Elevator' => 1, 'Escalator' => 2,
                'Stair' => 0, 'ExitPosition' => lonlat_pos(121.5172, 25.0465), 'LocationDescription' => '近忠孝西路'],
        ],
        'v2/Bike/Station/City/Taipei' => [
            ['StationUID' => 'TPE500101001', 'StationName' => ['Zh_tw' => 'YouBike2.0_捷運公館站(2號出口)', 'En' => 'YouBike2.0_MRT Gongguan'],
                'StationPosition' => lonlat_pos(121.53470, 25.01475), 'BikesCapacity' => 28],
        ],
        'v2/Bus/Route/City/Taipei' => [
            ['RouteUID' => 'TPE10132', 'RouteName' => ['Zh_tw' => '307', 'En' => '307'], 'DepartureStopNameZh' => '莒光',
                'DestinationStopNameZh' => '板橋前站', 'Operators' => [['OperatorID' => '100', 'OperatorName' => ['Zh_tw' => '大都會客運']]]],
            ['RouteUID' => 'TPE10785', 'RouteName' => ['Zh_tw' => '0東'], 'Operators' => [['OperatorID' => '200', 'OperatorName' => ['Zh_tw' => '首都客運']]]],
        ],
        'v2/Bus/StopOfRoute/City/Taipei' => [
            ['RouteUID' => 'TPE10132', 'RouteName' => ['Zh_tw' => '307'], 'Direction' => 0, 'Stops' => [
                ['StopUID' => 'TPE1', 'StopSequence' => 1, 'StopName' => ['Zh_tw' => '公館'], 'StopPosition' => lonlat_pos(121.5344, 25.0145), 'StationID' => '100'],
                ['StopUID' => 'TPE2', 'StopSequence' => 2, 'StopName' => ['Zh_tw' => '臺大醫院'], 'StopPosition' => lonlat_pos(121.5190, 25.0420)],
            ]],
            ['RouteUID' => 'TPE10132', 'RouteName' => ['Zh_tw' => '307'], 'Direction' => 1, 'Stops' => [
                ['StopUID' => 'TPE3', 'StopSequence' => 1, 'StopName' => ['Zh_tw' => '公館'], 'StopPosition' => lonlat_pos(121.5340, 25.0148)],
            ]],
            ['RouteUID' => 'TPE10785', 'RouteName' => ['Zh_tw' => '0東'], 'Direction' => 0, 'Stops' => [
                ['StopUID' => 'TPE4', 'StopSequence' => 1, 'StopName' => ['Zh_tw' => '公館'], 'StopPosition' => lonlat_pos(121.5346, 25.0143)],
            ]],
        ],
        'v2/Bus/Stop/City/Taipei' => [['StopUID' => 'TPE1', 'StopName' => ['Zh_tw' => '公館'], 'StopPosition' => lonlat_pos(121.5344, 25.0145), 'Bearing' => 'E']],
        'v2/Bus/Schedule/City/Taipei' => [
            ['RouteUID' => 'TPE10132', 'Direction' => 0, 'Frequencys' => [
                ['StartTime' => '05:30', 'EndTime' => '22:30', 'MinHeadwayMins' => 8, 'MaxHeadwayMins' => 12, 'ServiceDay' => $weekdays]]],
        ],
    ];
}

/** 在這個行程裡跑一次建資料庫的程式 */
function run_seed(array $args = []): string
{
    require_once LIB_DIR . '/seed.php';
    ob_start();
    seed_main($args);
    return ob_get_clean();
}

/** 一條 4 站的捷運線：站1→站2 120 秒，站2 停 30 秒，站2→站3 100 秒，站3 停 25 秒，站3→站4 90 秒（全程 365 秒） */
function metro_fixture(): array
{
    $one = fn($day) => array_fill_keys(WEEKDAYS, 0) + [$day => 1];
    $hops = [['Sequence' => 1, 'FromStationID' => 'BL01', 'ToStationID' => 'BL02', 'RunTime' => 120, 'StopTime' => 0],
        ['Sequence' => 2, 'FromStationID' => 'BL02', 'ToStationID' => 'BL03', 'RunTime' => 100, 'StopTime' => 30],
        ['Sequence' => 3, 'FromStationID' => 'BL03', 'ToStationID' => 'BL04', 'RunTime' => 90, 'StopTime' => 25]];
    $weekday = [];
    foreach (['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'] as $d) {
        $weekday[] = ['LineID' => 'BL', 'RouteID' => 'BL-1', 'ServiceDay' => array_merge(array_fill_keys(WEEKDAYS, 0), [$d => 1]), 'Headways' => [
            ['StartTime' => '06:00', 'EndTime' => '07:00', 'MinHeadwayMins' => 6, 'MaxHeadwayMins' => 8],
            ['StartTime' => '07:00', 'EndTime' => '09:00', 'MinHeadwayMins' => 2, 'MaxHeadwayMins' => 4],
            ['StartTime' => '08:30', 'EndTime' => '24:00', 'MinHeadwayMins' => 4, 'MaxHeadwayMins' => 8]]];
    }
    $weekend = [['LineID' => 'BL', 'RouteID' => 'BL-1', 'ServiceDay' => array_merge(array_fill_keys(WEEKDAYS, 0), ['Saturday' => 1, 'Sunday' => 1]),
        'Headways' => [['StartTime' => '06:00', 'EndTime' => '00:00', 'MinHeadwayMins' => 5, 'MaxHeadwayMins' => 7]]]];
    $stations = [];
    for ($i = 1; $i <= 4; $i++) {
        $stations[] = ['StationID' => sprintf('BL%02d', $i), 'StationName' => ['Zh_tw' => "站$i"],
            'StationPosition' => ['PositionLon' => 121.4 + $i * 0.01, 'PositionLat' => 25.0]];
    }
    return ['stations' => $stations, 'lines' => [['LineID' => 'BL', 'LineName' => ['Zh_tw' => '板南線']]],
        's2s' => [['LineID' => 'BL', 'RouteID' => 'BL-1', 'TravelTimes' => $hops], ['LineID' => 'BL', 'RouteID' => 'BL-1', 'TravelTimes' => $hops]],
        'frequency' => array_merge($weekday, $weekend)];
}

function wed_0800(): DateTimeImmutable
{
    return new DateTimeImmutable('2026-11-25T08:00:00+08:00');
}

/** 清掉快取、狀態檔（同一個檔案裡的測試互不影響） */
function reset_state(): void
{
    foreach (glob(DATA_DIR . '/cache/*/*') ?: [] as $f) {
        @unlink($f);
    }
    foreach (glob(DATA_DIR . '/state/*') ?: [] as $f) {
        @unlink($f);
    }
    cache_forget_memory();
}

/** 假的 TDX 旅運規劃回應：公車 307 轉板南線、公車 0東直達（2026-11-25 早上） */
function maas_fixture(): array
{
    $pt = fn($name, $lat, $lon, $time) => ['time' => "2026-11-25T$time:00", 'place' => ['name' => $name, 'location' => ['lat' => $lat, 'lng' => $lon]]];
    $walk = fn($a, $b, $sec, $m) => ['type' => 'pedestrian', 'departure' => $a, 'arrival' => $b, 'travelSummary' => ['duration' => $sec, 'length' => $m]];
    $o = fn($t) => $pt('', 25.0145, 121.5343, $t);
    $d = fn($t) => $pt('', 25.0478, 121.5170, $t);
    return ['data' => ['routes' => [
        ['sections' => [
            $walk($o('08:05'), $pt('公館', 25.0146, 121.5341, '08:10'), 300, 350),
            ['type' => 'transit', 'transport' => ['mode' => 'Bus', 'name' => '307', 'shortName' => '307', 'headsign' => '板橋', 'fare' => ['price' => 15]],
                'agency' => ['name' => '首都客運'], 'departure' => $pt('公館', 25.0146, 121.5341, '08:10'), 'arrival' => $pt('西門', 25.0421, 121.5081, '08:30'),
                'intermediateStops' => [['departure' => $pt('臺大醫院', 25.042, 121.519, '08:24')]]],
            $walk($pt('西門', 25.0421, 121.5081, '08:30'), $pt('西門站 出口1', 25.0420, 121.5080, '08:33'), 180, 120),
            ['type' => 'transit', 'transport' => ['mode' => 'Transit'], 'departure' => $pt('西門站 出口1', 25.0420, 121.5080, '08:33'),
                'arrival' => $pt('西門', 25.04205, 121.50807, '08:34')],
            ['type' => 'transit', 'transport' => ['mode' => 'Subway', 'name' => '板南線', 'shortName' => '板南線', 'headsign' => '南港展覽館', 'fare' => ['price' => 20]],
                'agency' => ['name' => '臺北捷運'], 'departure' => $pt('西門', 25.04205, 121.50807, '08:36'), 'arrival' => $pt('台北車站', 25.04612, 121.51703, '08:38')],
            $walk($pt('台北車站', 25.04612, 121.51703, '08:38'), $d('08:42'), 240, 260),
        ]],
        ['sections' => [
            $walk($o('08:08'), $pt('公館', 25.0146, 121.5341, '08:14'), 360, 400),
            ['type' => 'transit', 'transport' => ['mode' => 'Bus', 'name' => '0東', 'shortName' => '0東', 'headsign' => '臺北車站', 'fare' => ['price' => 15]],
                'agency' => ['name' => '大都會客運'], 'departure' => $pt('公館', 25.0146, 121.5341, '08:15'), 'arrival' => $pt('臺北車站', 25.0470, 121.5168, '08:47')],
            $walk($pt('臺北車站', 25.0470, 121.5168, '08:47'), $d('08:49'), 120, 100),
        ]],
    ]]];
}

function tra_fixture(): array
{
    $p = fn($lon, $lat) => ['PositionLon' => $lon, 'PositionLat' => $lat];
    return [
        'v3/Rail/TRA/Station' => ['Stations' => [
            ['StationID' => '1000', 'StationName' => ['Zh_tw' => '臺北'], 'StationPosition' => $p(121.0, 25.0)],
            ['StationID' => '1010', 'StationName' => ['Zh_tw' => '萬華'], 'StationPosition' => $p(121.1, 25.1)],
            ['StationID' => '1020', 'StationName' => ['Zh_tw' => '板橋'], 'StationPosition' => $p(121.2, 25.1)]]],
        'v3/Rail/TRA/DailyTrainTimetable/Today' => ['TrainTimetables' => [
            ['TrainInfo' => ['TrainNo' => '152', 'TrainTypeName' => ['Zh_tw' => '自強(3000)'], 'StartingStationName' => ['Zh_tw' => '臺北'],
                'EndingStationName' => ['Zh_tw' => '板橋']], 'StopTimes' => [
                ['StopSequence' => 2, 'StationID' => '1010', 'StationName' => ['Zh_tw' => '萬華'], 'ArrivalTime' => '23:55', 'DepartureTime' => '23:56'],
                ['StopSequence' => 1, 'StationID' => '1000', 'StationName' => ['Zh_tw' => '臺北'], 'ArrivalTime' => '23:45', 'DepartureTime' => '23:45'],
                ['StopSequence' => 3, 'StationID' => '1020', 'StationName' => ['Zh_tw' => '板橋'], 'ArrivalTime' => '00:05', 'DepartureTime' => '00:05']]]]],
        'v3/Rail/TRA/TrainLiveBoard' => ['TrainLiveBoards' => [['TrainNo' => '152', 'StationID' => '1010', 'TrainStationStatus' => 2, 'DelayTime' => 3]]],
        'v3/Rail/TRA/Shape' => ['Shapes' => [['LineID' => 'WL', 'Geometry' => 'LINESTRING(121.0 25.0, 121.0 25.1, 121.1 25.1, 121.2 25.1)']]],
    ];
}
