<?php
// 畫面測試用的假資料：一條捷運線、一班臺鐵、雙北公車開放資料、YouBike（星期三早上 8 點）
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../test_open_bus.php';

function ui_routes(): array
{
    $p = fn($lon, $lat) => ['PositionLon' => $lon, 'PositionLat' => $lat];
    $routes = sample_tdx();
    // 站內、站牌提示用：西門、台北車站有好幾個出口；公館站牌有地址
    $routes['v2/Rail/Metro/StationExit/TRTC'] = [
        ['StationID' => 'BL11', 'ExitID' => '1', 'ExitName' => ['Zh_tw' => '出口1'], 'Elevator' => 0, 'Escalator' => 1, 'Stair' => 1, 'ExitPosition' => $p(121.5079, 25.0424)],
        ['StationID' => 'BL11', 'ExitID' => '6', 'ExitName' => ['Zh_tw' => '出口6'], 'Elevator' => 1, 'Escalator' => 1, 'Stair' => 1, 'ExitPosition' => $p(121.5068, 25.0428)],
        ['StationID' => 'BL12', 'ExitID' => 'M3', 'ExitName' => ['Zh_tw' => 'M3出口'], 'Elevator' => 1, 'Escalator' => 2, 'Stair' => 0, 'ExitPosition' => $p(121.5172, 25.0465)],
        ['StationID' => 'BL12', 'ExitID' => 'M8', 'ExitName' => ['Zh_tw' => 'M8出口'], 'Elevator' => 1, 'Escalator' => 1, 'Stair' => 1, 'ExitPosition' => $p(121.5167, 25.0476)],
        ['StationID' => 'BL12', 'ExitID' => 'Z10', 'ExitName' => ['Zh_tw' => 'Z10出口'], 'Elevator' => 0, 'Escalator' => 1, 'Stair' => 1, 'ExitPosition' => $p(121.5205, 25.0455)]];
    $routes['v2/Bus/Stop/City/Taipei'][0]['StopAddress'] = '羅斯福路4段108號前(向東)';
    $routes['v2/Rail/Metro/Shape/TRTC'] = [['LineID' => 'BL', 'LineName' => ['Zh_tw' => '板南線'],
        'Geometry' => 'LINESTRING(121.50807 25.04205, 121.5125 25.0442, 121.51703 25.04612)']];
    $routes['v2/Rail/THSR/Station'] = [
        ['StationID' => '1000', 'StationName' => ['Zh_tw' => '台北'], 'StationPosition' => $p(121.5168, 25.0478)],
        ['StationID' => '1010', 'StationName' => ['Zh_tw' => '板橋'], 'StationPosition' => $p(121.4644, 25.0136)]];
    $routes['v2/Rail/THSR/DailyTimetable/Today'] = [['DailyTrainInfo' => ['TrainNo' => '0123', 'StartingStationName' => ['Zh_tw' => '南港'],
        'EndingStationName' => ['Zh_tw' => '左營']], 'StopTimes' => [
        ['StopSequence' => 1, 'StationID' => '1000', 'StationName' => ['Zh_tw' => '台北'], 'DepartureTime' => '07:57'],
        ['StopSequence' => 2, 'StationID' => '1010', 'StationName' => ['Zh_tw' => '板橋'], 'ArrivalTime' => '08:05', 'DepartureTime' => '08:06']]]];
    $routes['v2/Rail/THSR/Shape'] = [['Geometry' => 'LINESTRING(121.5168 25.0478, 121.49 25.03, 121.4644 25.0136)']];
    $routes['v2/Bike/Station/City/Taipei'] = [
        ['StationUID' => 'TPE500101001', 'StationName' => ['Zh_tw' => 'YouBike2.0_捷運公館站(2號出口)'], 'StationPosition' => $p(121.53470, 25.01475), 'BikesCapacity' => 28],
        ['StationUID' => 'TPE500101002', 'StationName' => ['Zh_tw' => 'YouBike2.0_捷運西門站(6號出口)'], 'StationPosition' => $p(121.5075, 25.0434), 'BikesCapacity' => 20],
        ['StationUID' => 'TPE500101003', 'StationName' => ['Zh_tw' => 'YouBike2.0_中山堂'], 'StationPosition' => $p(121.5105, 25.0432), 'BikesCapacity' => 16]];
    $routes['v2/Bike/Availability/City/Taipei'] = [
        ['StationUID' => 'TPE500101001', 'AvailableRentBikes' => 7, 'AvailableReturnBikes' => 21, 'ServiceStatus' => 1, 'AvailableRentBikesDetail' => ['ElectricBikes' => 2]],
        ['StationUID' => 'TPE500101002', 'AvailableRentBikes' => 0, 'AvailableReturnBikes' => 20, 'ServiceStatus' => 1],
        ['StationUID' => 'TPE500101003', 'AvailableRentBikes' => 9, 'AvailableReturnBikes' => 7, 'ServiceStatus' => 1]];
    $routes['v3/Rail/TRA/Station'] = ['Stations' => [
        ['StationID' => '1000', 'StationName' => ['Zh_tw' => '臺北'], 'StationPosition' => $p(121.517, 25.047)],
        ['StationID' => '1010', 'StationName' => ['Zh_tw' => '萬華'], 'StationPosition' => $p(121.500, 25.033)],
        ['StationID' => '1020', 'StationName' => ['Zh_tw' => '板橋'], 'StationPosition' => $p(121.464, 25.014)]]];
    $routes['v3/Rail/TRA/DailyTrainTimetable/Today'] = ['TrainTimetables' => [
        ['TrainInfo' => ['TrainNo' => '1234', 'TrainTypeName' => ['Zh_tw' => '區間'], 'StartingStationName' => ['Zh_tw' => '臺北'],
            'EndingStationName' => ['Zh_tw' => '板橋']], 'StopTimes' => [
            ['StopSequence' => 1, 'StationID' => '1000', 'StationName' => ['Zh_tw' => '臺北'], 'ArrivalTime' => '07:50', 'DepartureTime' => '07:50'],
            ['StopSequence' => 2, 'StationID' => '1010', 'StationName' => ['Zh_tw' => '萬華'], 'ArrivalTime' => '07:55', 'DepartureTime' => '07:56'],
            ['StopSequence' => 3, 'StationID' => '1020', 'StationName' => ['Zh_tw' => '板橋'], 'ArrivalTime' => '08:05', 'DepartureTime' => '08:05']]]]];
    $routes['v3/Rail/TRA/TrainLiveBoard'] = ['TrainLiveBoards' => [['TrainNo' => '1234', 'StationID' => '1010', 'TrainStationStatus' => 2, 'DelayTime' => 2]]];
    $routes['v3/Rail/TRA/Shape'] = ['Shapes' => [['LineID' => 'WL', 'Geometry' => 'LINESTRING(121.517 25.047, 121.500 25.033, 121.464 25.014)']]];
    foreach (ob_fixture() as $name => $rows) {
        $routes["blobbus/Get$name.gz"] = gzencode(json_encode(['BusInfo' => $rows]));
    }
    $routes['api/maas/routing'] = maas_fixture();
    $routes['opensky-network.org/api/states/all'] = ['time' => 1764028800, 'states' => [
        ['8991ae', 'EVA226 ', 'Taiwan', 0, 0, 121.48, 25.02, 900, false, 80.0, 120.0, -4.0, null, 950, '1234', false, 0, 4],
        ['899123', 'CAL1801', 'Taiwan', 0, 0, 121.53, 25.06, 300, false, 70.0, 100.0, -3.0, null, 320, '4321', false, 0, 6],
        ['899777', 'NAS21  ', 'Taiwan', 0, 0, 121.50, 25.075, 250, false, 40.0, 30.0, 0.0, null, 260, '7000', false, 0, 8],
        ['899888', 'B68801 ', 'Taiwan', 0, 0, 121.455, 25.07, 600, false, 45.0, 200.0, 0.0, null, 620, '7001', false, 0, 2]]];
    $routes['v3/Ship/LivePosition'] = ['VesselPositions' => [
        ['MMSI' => '416002629', 'PositionLat' => 25.035, 'PositionLon' => 121.49, 'SOG' => 0, 'COG' => 90, 'Heading' => 511, 'GPSTime' => '2026-11-25T07:58:00+08:00'],
        ['MMSI' => '416123456', 'VesselName' => ['Zh_tw' => '藍白號', 'En' => 'BLUE WHITE'], 'VesselType' => 60, 'NavigationalStatus' => 0,
            'PositionLat' => 25.04, 'PositionLon' => 121.505, 'SOG' => 12.5, 'COG' => 45, 'Heading' => 44, 'CallSign' => 'BR3456', 'Length' => 38,
            'Width' => 8, 'Destination' => 'XIAOLIUQIU', 'GPSTime' => '2026-11-25T07:59:00+08:00']]];
    $routes['api.adsbdb.com/v0/aircraft/8991ae'] = ['response' => ['aircraft' => ['type' => 'A321 271NX', 'icao_type' => 'A21N', 'manufacturer' => 'Airbus',
        'registration' => 'B-16201', 'registered_owner' => 'EVA Airways']]];
    $routes['api.adsbdb.com/v0/callsign/EVA226'] = ['response' => ['flightroute' => ['airline' => ['name' => 'EVA Air'],
        'origin' => ['iata_code' => 'TSA', 'name' => 'Songshan', 'latitude' => 25.069, 'longitude' => 121.552],
        'destination' => ['iata_code' => 'HND', 'name' => 'Haneda', 'latitude' => 35.55, 'longitude' => 139.78]]]];
    $routes['opensky-network.org/api/tracks/all'] = ['icao24' => '8991ae', 'startTime' => 1764028200, 'path' => [
        [1764028200, 25.069, 121.552, 0, 100, true], [1764028400, 25.05, 121.53, 600, 230, false], [1764028600, 25.03, 121.50, 900, 250, false]]];
    // 公車 307 的發車時刻表：往臺北車站一班一班列出、往西門用班距
    $wd = ['Monday' => 1, 'Tuesday' => 1, 'Wednesday' => 1, 'Thursday' => 1, 'Friday' => 1];
    $we = ['Saturday' => 1, 'Sunday' => 1];
    $trip = fn($t, $day) => ['ServiceDay' => $day, 'StopTimes' => [['StopSequence' => 1, 'DepartureTime' => $t]]];
    $routes['v2/Bus/Schedule/City/Taipei'] = [
        ['RouteUID' => 'TPE10132', 'Direction' => 0, 'Timetables' => array_merge(
            array_map(fn($t) => $trip($t, $wd), ['05:30', '05:50', '06:10', '06:30', '06:45', '07:00', '07:12', '07:24', '07:36', '07:48', '08:00', '08:12', '08:24', '08:36', '08:48', '09:00', '09:20', '09:40', '10:00', '22:30', '23:00']),
            array_map(fn($t) => $trip($t, $we), ['06:00', '06:30', '07:00', '07:30', '08:00', '22:00']))],
        ['RouteUID' => 'TPE10132', 'Direction' => 1, 'Frequencys' => [
            ['StartTime' => '05:30', 'EndTime' => '07:00', 'MinHeadwayMins' => 10, 'MaxHeadwayMins' => 15, 'ServiceDay' => $wd],
            ['StartTime' => '07:00', 'EndTime' => '09:00', 'MinHeadwayMins' => 6, 'MaxHeadwayMins' => 8, 'ServiceDay' => $wd]]]];
    // 公車 307 的路線形狀（彎彎曲曲沿著道路）、OSRM 步行路徑
    $routes['v2/Bus/Shape/City/Taipei/307'] = [['RouteName' => ['Zh_tw' => '307'], 'Direction' => 0,
        'Geometry' => 'LINESTRING(121.5341 25.0146, 121.5300 25.0200, 121.5240 25.0280, 121.5190 25.0420, 121.5140 25.0430, 121.5081 25.0421)']];
    $routes['routed-foot/route/v1/driving/'] = fn($url) => (function ($url) {
        preg_match('#driving/([\d.]+),([\d.]+);([\d.]+),([\d.]+)#', $url, $m);
        $a = [(float) $m[1], (float) $m[2]]; $b = [(float) $m[3], (float) $m[4]];
        return ['routes' => [['distance' => round(distance_m($a[1], $a[0], $b[1], $b[0]) * 1.25),
            'geometry' => ['coordinates' => [$a, [$a[0], ($a[1] + $b[1]) / 2], [$b[0], ($a[1] + $b[1]) / 2], $b]]]]];
    })($url);
    return $routes;
}
