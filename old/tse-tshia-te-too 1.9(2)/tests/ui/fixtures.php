<?php
// 畫面測試用的假資料：一條捷運線、一班臺鐵、雙北公車開放資料、YouBike（星期三早上 8 點）
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../test_open_bus.php';

function ui_routes(): array
{
    $p = fn($lon, $lat) => ['PositionLon' => $lon, 'PositionLat' => $lat];
    $routes = sample_tdx();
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
        ['8991ae', 'EVA226 ', 'Taiwan', 0, 0, 121.48, 25.02, 900, false, 80.0, 120.0, -4.0, null, 950, '1234'],
        ['899123', 'CAL1801', 'Taiwan', 0, 0, 121.53, 25.06, 300, false, 70.0, 100.0, -3.0, null, 320, '4321']]];
    $routes['v3/Ship/LivePosition'] = ['VesselPositions' => []];
    return $routes;
}
