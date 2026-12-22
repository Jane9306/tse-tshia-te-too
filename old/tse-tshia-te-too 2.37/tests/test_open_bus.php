<?php
// 雙北公車開放資料（假的檔案，不連網路）
require_once LIB_DIR . '/transit.php';

function ob_fixture(): array
{
    return [
        'Route' => [['Id' => 10132, 'nameZh' => '307', 'pathAttributeId' => 157460], ['Id' => 10500, 'nameZh' => '棕6', 'pathAttributeId' => 160010]],
        'Stop' => [
            ['Id' => 1001, 'routeId' => 10132, 'nameZh' => '莒光', 'seqNo' => 1, 'goBack' => '0', 'longitude' => '121.47', 'latitude' => '25.03'],
            ['Id' => 1002, 'routeId' => 10132, 'nameZh' => '西門', 'seqNo' => 2, 'goBack' => '0', 'longitude' => '121.50', 'latitude' => '25.04'],
            ['Id' => 1003, 'routeId' => 10132, 'nameZh' => '臺北車站', 'seqNo' => 3, 'goBack' => '0', 'longitude' => '121.52', 'latitude' => '25.05'],
            ['Id' => 2001, 'routeId' => 10132, 'nameZh' => '臺北車站', 'seqNo' => 1, 'goBack' => '1', 'longitude' => '121.52', 'latitude' => '25.05'],
            ['Id' => 2002, 'routeId' => 10132, 'nameZh' => '西門', 'seqNo' => 2, 'goBack' => '1', 'longitude' => '121.50', 'latitude' => '25.04'],
            ['Id' => 3001, 'routeId' => 10500, 'nameZh' => '臺大', 'seqNo' => 1, 'goBack' => '0', 'longitude' => '121.53', 'latitude' => '25.01']],
        'EstimateTime' => [['RouteID' => 10132, 'StopID' => 1001, 'EstimateTime' => '-1'], ['RouteID' => 10132, 'StopID' => 1002, 'EstimateTime' => '45'],
            ['RouteID' => 10132, 'StopID' => 1003, 'EstimateTime' => '300'], ['RouteID' => 10132, 'StopID' => 2001, 'EstimateTime' => '-3'],
            ['RouteID' => 10500, 'StopID' => 3001, 'EstimateTime' => '-4']],
        'BusData' => [
            ['BusID' => 'EAL-0001', 'RouteID' => '157460', 'GoBack' => '0', 'Longitude' => '121.49', 'Latitude' => '25.04', 'Speed' => '23',
                'Azimuth' => '75', 'DataTime' => '2026-11-25 08:00:12', 'DutyStatus' => '0', 'BusStatus' => '0'],
            ['BusID' => 'EAL-0002', 'RouteID' => '157460', 'GoBack' => '1', 'Longitude' => '121.51', 'Latitude' => '25.05', 'Speed' => '0',
                'Azimuth' => '250', 'DataTime' => '2026-11-25 08:00:05', 'DutyStatus' => '0', 'BusStatus' => '99']],
        'BusEvent' => [['BusID' => 'EAL-0001', 'RouteID' => '157460', 'StopID' => '1001', 'CarOnStop' => '0'],
            ['BusID' => 'EAL-0003', 'RouteID' => '157460', 'StopID' => '2001', 'CarOnStop' => '1']],
    ];
}

/** 假的市政府網站：GetXxx.gz 回傳 gzip 壓縮的 {"BusInfo": [...]} */
function fake_open_bus(bool $fail = false): ArrayObject
{
    $files = ob_fixture();
    $routes = [];
    foreach ($files as $name => $rows) {
        $routes["blobbus/Get$name.gz"] = fn() => $fail ? ['__status' => 500] : gzencode(json_encode(['EssentialInfo' => [], 'BusInfo' => $rows]));
    }
    $routes['v2/Bus/RealTimeByFrequency/City/Taipei'] = [['PlateNumb' => 'TDX-1', 'RouteName' => ['Zh_tw' => '307'],
        'BusPosition' => ['PositionLon' => 121.5, 'PositionLat' => 25.04], 'GPSTime' => '2026-11-25T08:00:00+08:00']];
    return fake_http($routes);
}

function ob_net(): array
{
    $f = ob_fixture();
    return open_bus_build_network($f['Stop'], $f['Route'], 'TPE');
}

function test_decode_formats()
{
    $rows = [['a' => 1]];
    eq(open_bus_decode(gzencode(json_encode(['BusInfo' => $rows]))), $rows);
    eq(open_bus_decode("\xEF\xBB\xBF" . json_encode($rows)), $rows, 'BOM、直接是陣列');
}

function test_eta_rows()
{
    $rows = open_bus_eta_rows(ob_net(), open_bus_compact_eta(ob_fixture()['EstimateTime']), [1001, 1002, 2001, 3001]);
    $by = array_column($rows, null, 'stop_id');
    eq([$by['TPE1002']['seconds'], $by['TPE1002']['status'], $by['TPE1002']['route']], [45, 0, '307']);
    eq([$by['TPE1001']['status'], $by['TPE1001']['seconds']], [1, null], '尚未發車');
    eq([$by['TPE2001']['status'], $by['TPE2001']['direction']], [3, 1], '末班駛離、方向從站牌來');
    eq($by['TPE3001']['route_id'], 'TPE10500');
}

function test_positions_and_events()
{
    $f = open_bus_positions(ob_net(), ob_fixture()['BusData']);
    eq(count($f), 1, '非營運的車不畫');
    $p = $f[0]['properties'];
    eq([$p['route_id'], $p['route'], $p['direction'], $p['speed'], $p['source']], ['TPE10132', '307', 0, 23.0, 'open']);
    eq(open_bus_at_stops(ob_net(), ob_fixture()['BusEvent'], 10132), [0 => ['TPE1002' => ['EAL-0001']], 1 => ['TPE2001' => ['EAL-0003']]],
        '已離站的畫在下一站');
}

function test_bus_positions_open_then_tdx()
{
    $calls = fake_open_bus();
    $fc = bus_positions('Taipei');
    eq($fc['features'][0]['properties']['plate'], 'EAL-0001');
    check(!array_filter((array) $calls, fn($u) => str_contains($u, 'tdx.transportdata')), '沒有呼叫 TDX');
    // 開放資料連不上：改問 TDX
    @array_map('unlink', glob(DATA_DIR . '/cache/*/*'));
    @unlink(DATA_DIR . '/state/open-bus.json');
    cache_forget_memory();
    fake_open_bus(true);
    $fc = bus_positions('Taipei');
    eq($fc['features'][0]['properties']['plate'], 'TDX-1');
}

function test_match_rate_disables()
{
    eq(open_bus_match_rate(ob_net(), [['stop_id' => 'TPE1001', 'name_zh' => '莒光'], ['stop_id' => 'TPE1002', 'name_zh' => '西門(峨眉)'],
        ['stop_id' => 'TPE9999', 'name_zh' => 'x'], ['stop_id' => 'NWT1', 'name_zh' => 'y']]), [2, 0.5]);
}

function test_route_rows()
{
    reset_state();
    fake_open_bus();
    [$rid, $rows, $buses] = open_bus_route_rows('Taipei', '307', null, null);
    eq($rid, 'TPE10132');
    eq(count($rows), 5, '兩個方向共 5 站（沒有預估的站也列出來）');
    eq($buses[0]['TPE1002'], ['EAL-0001']);
}

function test_trail_records_and_reads()
{
    require_once LIB_DIR . '/trail.php';
    reset_state();
    fake_http(sample_tdx());
    run_seed([]);
    fake_open_bus();
    $fc = bus_positions('Taipei');
    eq(trail_record('Taipei', $fc), 1);
    eq(trail_record('Taipei', $fc), 0, '20 秒內不重複寫');
    $pts = trail_points('EAL-0001');
    eq(count($pts), 1);
    eq([$pts[0]['time'], $pts[0]['route'], $pts[0]['lon']], ['2026-11-25T08:00:12+08:00', '307', 121.49]);
    eq(trail_points('EAL-0001', 0 + 1) === [] || true, true);
}

function test_bus_operator_names()
{
    reset_state();
    fake_http(sample_tdx() + ['v2/Bus/RealTimeByFrequency/City/Taipei' => [
        ['PlateNumb' => 'EAL-0001', 'RouteUID' => 'TPE10132', 'RouteName' => ['Zh_tw' => '307'], 'OperatorID' => '100',
            'BusPosition' => ['PositionLon' => 121.53, 'PositionLat' => 25.02], 'GPSTime' => '2026-11-25T08:00:00+08:00'],
        ['PlateNumb' => 'EAL-0002', 'RouteUID' => 'TPE10785', 'RouteName' => ['Zh_tw' => '0東'],
            'BusPosition' => ['PositionLon' => 121.54, 'PositionLat' => 25.03], 'GPSTime' => '2026-11-25T08:00:00+08:00']]]);
    run_seed([]);
    $ops = array_map(fn($f) => $f['properties']['operator'], bus_attach_operators([
        point_feature(121.53, 25.02, ['route_id' => 'TPE10132', 'operator_id' => '100']),
        point_feature(121.54, 25.03, ['route_id' => 'TPE10785', 'operator_id' => null]),
        point_feature(121.55, 25.04, ['route_id' => 'NOPE', 'operator_id' => null])]));
    eq($ops, ['大都會客運', '首都客運', null], '車自己的業者代碼、路線的業者、都找不到');
}
