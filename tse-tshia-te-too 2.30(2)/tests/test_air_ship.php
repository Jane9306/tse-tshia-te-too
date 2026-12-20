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
    $p = $f[0]['properties'];
    eq([$p['callsign'], $p['speed'], $p['speed_kt'], $p['alt_ft'], $p['vrate_fpm'], $p['phase'], $p['band'], $p['airline'], $p['airline_type']],
        ['EVA123', 720, 389, 9843, 984, '爬升', 'low', '長榮航空', '台灣'], '公尺換英尺、公尺/秒換節；垂直速度 5 m/s 是爬升');
}

function test_flight_info()
{
    reset_state();
    fake_http(['api.adsbdb.com/v0/aircraft/8991a4' => ['__status' => 404], 'hexdb.io/api/v1/aircraft/8991a4' => ['Registration' => 'B-18101',
        'ICAOTypeCode' => 'A21N', 'Manufacturer' => 'Airbus', 'Type' => 'A321 271NX', 'RegisteredOwners' => 'China Airlines'],
        'api.adsbdb.com/v0/callsign/CAL100' => ['response' => ['flightroute' => ['airline' => ['name' => 'China Airlines'],
            'origin' => ['iata_code' => 'TPE', 'name' => 'Taiwan Taoyuan', 'latitude' => 25.08, 'longitude' => 121.23],
            'destination' => ['iata_code' => 'NRT', 'name' => 'Narita', 'latitude' => 35.76, 'longitude' => 140.39]]]]]);
    $i = flight_info('8991a4', 'CAL100');
    eq([$i['aircraft']['name'], $i['aircraft']['registration'], $i['aircraft']['source'], $i['aircraft']['wake']], ['Airbus A321neo', 'B-18101', 'hexdb', '中型（M）'],
        'adsbdb 查不到就改查 hexdb');
    eq([$i['route']['origin']['iata'], $i['route']['origin']['name'], $i['route']['destination']['name']], ['TPE', '台北桃園', '東京成田']);
    eq(flight_info('8991a4', 'N123AB')['route'], null, '私人飛機沒有航線');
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
    eq([$s['features'][0]['properties']['name'], $s['features'][0]['properties']['speed']], ['藍白號', 19]);
    $v = parse_vessel(['MMSI' => '416002629', 'PositionLat' => 22.6, 'PositionLon' => 120.27, 'SOG' => 0, 'Heading' => 511, 'VesselType' => 60,
        'NavigationalStatus' => 5, 'Foo' => 'bar'])['properties'];
    eq([$v['flag'], $v['type'], $v['kind'], $v['status'], $v['speed_kn'], $v['moving'], $v['heading'], $v['extra']],
        ['臺灣', '客船', 'passenger', '靠泊', 0.0, false, null, ['Foo' => 'bar']], 'MMSI 416 是臺灣；60 客船；5 靠泊；511 是沒有船艏向');
}

function test_aircraft_size_from_category()
{
    $row = fn($cat) => ['899070', 'EVA101 ', 'Taiwan', 0, 0, 121.2, 25.1, 3000, false, 200.0, 45.0, 0.0, null, 3100, '1234', false, 0, $cat];
    $f = parse_opensky(['states' => [$row(6), $row(3), $row(8), $row(0), array_slice($row(6), 0, 15)]]);
    eq(array_map(fn($x) => $x['properties']['size'], $f), ['heavy', 'medium', 'rotor', null, null], '重型、中型、直升機、沒資料、沒有 extended');
}
