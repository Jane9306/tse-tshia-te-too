<?php
// 航班、渡輪、全台設定
require_once LIB_DIR . '/air.php';
require_once LIB_DIR . '/ship.php';

function test_config_all()
{
    eq(list_env('NOPE_X', 'all', ['a', 'b']), ['a', 'b']);
    putenv('NOPE_X=Taipei, Kaohsiung');
    eq(list_env('NOPE_X', 'all', ['a']), ['Taipei', 'Kaohsiung']);
    eq(city_of_uid('THB1234'), 'InterCity', '公路客運的路線代碼');
}

function test_airports_and_fids()
{
    $p = fn($lat, $lon) => ['PositionLat' => $lat, 'PositionLon' => $lon];
    $air = parse_airports([['AirportID' => 'TSA', 'AirportName' => ['Zh_tw' => '臺北松山機場', 'En' => 'Taipei Songshan'], 'AirportPosition' => $p(25.0694, 121.5525)],
        ['AirportID' => 'NRT', 'AirportName' => ['Zh_tw' => '成田'], 'AirportPosition' => $p(35.77, 140.39)]]);
    eq(array_column($air, 'terminal_id'), ['air:TSA'], '只要臺灣的機場');
    putenv('FAKE_NOW=2026-11-25T08:00:00+08:00');
    $rows = parse_fids([
        ['AirlineID' => 'AE', 'FlightNumber' => '391', 'ArrivalAirportID' => 'MZG', 'ScheduleDepartureTime' => '2026-11-25T08:30', 'EstimatedDepartureTime' => '2026-11-25T08:50',
            'DepartureRemark' => '延誤 DELAYED', 'Gate' => '5'],
        ['AirlineID' => 'B7', 'FlightNumber' => '8701', 'ArrivalAirportID' => 'KNH', 'ScheduleDepartureTime' => '2026-11-25T06:00', 'ActualDepartureTime' => '2026-11-25T06:05'],
    ], 'Departure');
    eq(count($rows), 1, '兩小時前飛走的不列');
    eq([$rows[0]['flight'], $rows[0]['time'], $rows[0]['est'], $rows[0]['other']], ['AE391', '08:30', '08:50', 'MZG']);
}

function test_opensky_parse()
{
    $f = parse_opensky(['states' => [['8991ae', 'EVA123 ', 'Taiwan', 0, 0, 121.2, 25.1, 3000, false, 200.0, 45.0, 5.0, null, 3100, '1234'],
        ['x', '', 'T', 0, 0, null, null]]]);
    eq(count($f), 1);
    eq([$f[0]['properties']['callsign'], $f[0]['properties']['speed'], $f[0]['properties']['altitude']], ['EVA123', 720, 3100]);
}

function test_ports_and_positions()
{
    reset_state();
    $ports = parse_ports(['Ports' => [['PortID' => 'A01', 'PortName' => ['Zh_tw' => '東港'], 'PortPosition' => ['PositionLat' => 22.46, 'PositionLon' => 120.44]],
        ['PortID' => 'X', 'PortName' => ['Zh_tw' => '廈門'], 'PortPosition' => ['PositionLat' => 24.45, 'PositionLon' => 118.07]]]]);
    eq(array_column($ports, 'name_zh'), ['東港'], '只要臺灣附近的港口');
    fake_http(['v3/Ship/DailySchedule/Domestic' => ['__status' => 404], 'v3/Ship/DailySchedule' => ['DailySchedules' => [
        ['RouteName' => ['Zh_tw' => '東港－小琉球'], 'OperatorName' => ['Zh_tw' => '泰富'], 'StopTimes' => [
            ['PortID' => 'A01', 'PortName' => ['Zh_tw' => '東港'], 'DepartureTime' => '08:30'],
            ['PortID' => 'A02', 'PortName' => ['Zh_tw' => '小琉球'], 'ArrivalTime' => '09:00']]]]],
        'v3/Ship/LivePosition' => ['VesselPositions' => [['VesselName' => ['Zh_tw' => '藍白號'], 'VesselPosition' => ['PositionLat' => 22.4, 'PositionLon' => 120.4], 'Speed' => 10]]]]);
    $b = port_board('A01');
    eq([$b['rows'][0]['time'], $b['rows'][0]['to'], $b['rows'][0]['route']], ['08:30', '小琉球', '東港－小琉球'], '第一個網址 404 就換下一個');
    $s = ship_positions();
    eq([$s['features'][0]['properties']['name'], $s['features'][0]['properties']['speed']], ['藍白號', 19.0]);
}
