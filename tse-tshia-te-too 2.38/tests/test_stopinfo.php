<?php
// r12：站牌、車站的轉乘圖示、公車車輛資訊（時速、低地板）、站牌頁合併同一站的所有路線
require_once LIB_DIR . '/stopinfo.php';
require_once LIB_DIR . '/boards.php';
require_once LIB_DIR . '/sheets.php';

function test_stop_transfers_near_taipei_main()
{
    reset_state();
    fake_http(sample_tdx());
    run_seed();
    $t = stop_transfers(25.0461, 121.5170, ['TRTC:BL']);  // 在板南線的台北車站
    $kinds = array_column($t, 'kind');
    eq(array_slice($kinds, 0, 3), ['thsr', 'tra', 'metro'], '高鐵、臺鐵、捷運：' . implode(',', $kinds));
    $metro = $t[2];
    eq(array_column($metro['lines'], 'code'), ['R'], '板南線本身不列，列淡水信義線');
    eq([$metro['lines'][0]['color'], $metro['name']], ['#E3002C', '台北車站']);
    $all = stop_transfers(25.0461, 121.5170);
    $codes = array_column(array_values(array_filter($all, fn($x) => $x['kind'] === 'metro'))[0]['lines'], 'code');
    sort($codes);
    eq($codes, ['BL', 'R'], '公車站在台北車站旁：兩條捷運線都列');
    $gg = stop_transfers(25.0145, 121.5344);
    eq(array_column($gg, 'kind'), ['bike'], '公館站牌：附近只有 YouBike');
    eq([$gg[0]['count'], $gg[0]['distance'] < 50], [1, true]);
    eq(stop_transfers(24.0, 121.0), [], '附近什麼都沒有');
}

function test_metro_line_of_station()
{
    reset_state();
    fake_http(sample_tdx());
    run_seed();
    eq(metro_line_of_station('metro:TRTC:R10')['line']['name'], '淡水信義線');
    eq(metro_line_of_station('metro:TRTC:BL12')['line']['code'], 'BL', '兩個字母的線');
    eq(metro_line_of_station('metro:TRTC:Z99'), null);
}

function test_bus_stop_board_merges_same_stop()
{
    // 從路線頁點「公館」（bus:TPE1）：TDX 站牌代碼每條路線各一個，只查 TPE1 只會看到一條；要合併同名 400 公尺內的
    reset_state();
    $r = sample_tdx();
    fake_http($r);
    run_seed();
    $seen = [];
    $GLOBALS['HTTP_FAKE'] = null;
    fake_http($r + ['EstimatedTimeOfArrival/City/Taipei' => function ($url) use (&$seen) {
        $seen[] = urldecode($url);
        return [['RouteUID' => 'TPE10785', 'RouteName' => ['Zh_tw' => '0東'], 'StopUID' => 'TPE1', 'Direction' => 0, 'EstimateTime' => 300, 'StopStatus' => 0, 'PlateNumb' => 'KKA-1234'],
            ['RouteUID' => 'TPE10132', 'RouteName' => ['Zh_tw' => '307'], 'StopUID' => 'TPE3', 'Direction' => 1, 'EstimateTime' => 60 * 9, 'StopStatus' => 0, 'PlateNumb' => '-1']];
    }, 'v2/Bus/Vehicle/City/Taipei' => [['PlateNumb' => 'KKA-1234', 'VehicleType' => 1, 'IsElectric' => 1]]]);
    $b = place_board('bus:TPE1');
    eq($b['kind'], 'busgroup', '換成合併後的站');
    check(str_contains(implode(' ', $seen), "StopUID eq 'TPE3'") && str_contains(implode(' ', $seen), "StopUID eq 'TPE4'"), '三個站牌一起查');
    eq(array_column($b['bus'], 'route'), ['0東', '307'], '經過的路線都列出來，照幾分鐘到排');
    eq([$b['bus'][0]['plate'], $b['bus'][0]['car_type']], ['KKA-1234', '低地板'], '預估會來的車：車牌、低地板');
    eq(isset($b['bus'][1]['plate']), false, '車牌 -1：不寫');
    eq(array_column($b['transfers'], 'kind'), ['bike'], '站牌頁也有轉乘圖示');
    // 資料庫找不到這個代碼（例如開放資料的代碼）：用站名、位置找
    $b2 = place_board('bus:XXX999', ['name' => '公館', 'lat' => 25.0146, 'lon' => 121.5343]);
    eq($b2['kind'], 'busgroup', '用站名、位置找到同一站');
}

function test_bus_live_vehicles_speed_and_type()
{
    reset_state();
    // 其他縣市：地圖的公車圖層已經抓過（快取裡有），不再另外查 TDX 位置；車種一週查一次
    cache_put('bus:Kaohsiung', ['type' => 'FeatureCollection', 'features' => [
        ['type' => 'Feature', 'geometry' => null, 'properties' => ['plate' => 'KHH-001', 'route' => '紅1', 'speed' => 31.6, 'time' => '2026-11-25T07:59:00+08:00']],
        ['type' => 'Feature', 'geometry' => null, 'properties' => ['plate' => 'KHH-002', 'route' => '紅2', 'speed' => 10, 'time' => '2026-11-25T07:59:00+08:00']]]]);
    $calls = fake_http(['v2/Bus/Vehicle/City/Kaohsiung' => [['PlateNumb' => 'KHH-001', 'VehicleType' => 2]]]);
    $v = bus_live_vehicles('Kaohsiung', '紅1', true);
    eq(array_keys($v), ['KHH-001'], '只留這條路線的車');
    eq([$v['KHH-001']['speed'], $v['KHH-001']['type']], [32, '大復康巴士']);
    eq(count(array_filter((array) $calls, fn($u) => str_contains($u, 'RealTimeByFrequency'))), 0, '已經有位置快取：不另外查');
    eq(bus_live_vehicles('Kaohsiung', '紅1', false), [], '這條路線沒有車：什麼都不查');
    eq(bus_vehicle_fields(['speed' => 0, 'type' => null, 'electric' => null]), ['speed' => 0], '停車（0）也要留著');
}

function test_bus_sheet_has_vehicle_info_and_transfers()
{
    reset_state();
    $r = sample_tdx();
    fake_http($r);
    run_seed();
    // 用 TDX 的路線資料，車停在公館（0東 的公館站牌是 TPE4）
    $r['RealTimeNearStop/City/Taipei'] = [['RouteUID' => 'TPE10785', 'Direction' => 0, 'StopUID' => 'TPE4', 'PlateNumb' => 'KKA-1234', 'A2EventType' => 1]];
    $r['RealTimeByFrequency/City/Taipei/'] = [['PlateNumb' => 'KKA-1234', 'Speed' => 0, 'GPSTime' => '2026-11-25T07:59:30+08:00']];
    $r['v2/Bus/Vehicle/City/Taipei'] = [['PlateNumb' => 'KKA-1234', 'VehicleType' => 1]];
    fake_http($r);
    $sheet = bus_sheet_data('Taipei', 'TPE10785', '0東');
    $stops = $sheet['directions'][0]['stops'];
    $gg = array_values(array_filter($stops, fn($s) => $s['id'] === 'TPE4'))[0] ?? null;
    check($gg !== null, '公館在路線上');
    eq([$gg['buses'][0]['plate'], $gg['buses'][0]['speed'] ?? null, $gg['buses'][0]['car_type'] ?? null], ['KKA-1234', 0, '低地板'], '車牌、時速（停車）、低地板');
    eq(array_column($gg['transfers'] ?? [], 'kind'), ['bike'], '公館站：YouBike 圖示');
}

function test_bus_subroute_variants()
{
    // 全面檢查「不同終點、不同停靠」：公車附屬路線（區間車、繞駛）有主線沒有的站時，另外一個分頁，不會被最長的那條蓋掉
    reset_state();
    $r = sample_tdx();
    $pos = fn($lon, $lat) => ['PositionLon' => $lon, 'PositionLat' => $lat];
    $r['v2/Bus/StopOfRoute/City/Taipei'][] = ['RouteUID' => 'TPE10132', 'SubRouteName' => ['Zh_tw' => '307區'], 'Direction' => 0, 'Stops' => [
        ['StopUID' => 'TPE1', 'StopSequence' => 1, 'StopName' => ['Zh_tw' => '公館'], 'StopPosition' => $pos(121.5344, 25.0145)],
        ['StopUID' => 'TPE9', 'StopSequence' => 2, 'StopName' => ['Zh_tw' => '景美'], 'StopPosition' => $pos(121.5410, 24.9930)]]];
    $r['v2/Bus/StopOfRoute/City/Taipei'][] = ['RouteUID' => 'TPE10132', 'Direction' => 0, 'Stops' => [  // 主線的一段：不另外列
        ['StopUID' => 'TPE1', 'StopSequence' => 1, 'StopName' => ['Zh_tw' => '公館'], 'StopPosition' => $pos(121.5344, 25.0145)]]];
    fake_http($r);
    $sheet = bus_sheet_data('Taipei', 'TPE10132', '307');
    $labels = array_map(fn($d) => $d['label'] ?? ('往 ' . $d['headsign']), $sheet['directions']);
    eq($labels, ['往 臺大醫院', '往 公館', '往 景美（區間）'], '主線兩個方向＋終點不同的區間車');
    $v = $sheet['directions'][2];
    eq([$v['direction'], array_column($v['stops'], 'name')], [0, ['公館', '景美']], '區間車照它自己的站序');
}

function test_bike_board_without_place_row()
{
    // 地圖的公共自行車圖層上點一站：站點頁要打得開；搜尋用的資料表裡沒有這一站（新設的站）時，用站名、位置當站點
    reset_state();
    fake_http(sample_tdx());
    run_seed();
    $b = place_board('bike:TPE500101001');
    eq([$b['kind'], $b['place']['name']], ['bike', '捷運公館站(2號出口)'], '資料表裡有的站');
    $n = place_board('bike:TPE599999999', ['name' => '新設的站', 'lat' => 25.02, 'lon' => 121.53]);
    eq([$n['kind'], $n['place']['name'], $n['place']['kind']], ['bike', '新設的站', 'bike'], '資料表裡沒有：用站名、位置');
    $err = null;
    try {
        place_board('bike:TPE599999999');
    } catch (AppError $e) {
        $err = $e->status;
    }
    eq($err, 404, '沒有站名、位置：還是說找不到');
}

function test_custom_rail_leg_and_stop_routes()
{
    // r12.1：自己組路線可以選臺鐵、高鐵（自動選最早能搭的車次）；公車可以從站牌找經過的路線
    require_once LIB_DIR . '/custom_routes.php';
    reset_state();
    $r = sample_tdx();
    fake_http($r);
    run_seed();
    $stops = custom_stop_routes(null, 25.0146, 121.5343);
    eq($stops[0]['name'], '公館', '附近的站牌');
    $names = array_values(array_unique(array_column($stops[0]['routes'], 'route')));
    sort($names);
    eq($names, ['0東', '307'], '經過的路線（馬路兩邊合在一起）');
    $dirs307 = array_column(array_filter($stops[0]['routes'], fn($x) => $x['route'] === '307'), 'direction');
    sort($dirs307);
    eq($dirs307, [0, 1], '307 兩個方向都在這一站：分開列（往哪裡不一樣）');
    eq(array_column(custom_stop_routes('公館', null, null), 'name'), ['公館'], '用站名找');
    $st = custom_rail_stations('tra', null, 25.046, 121.517);
    eq($st[0]['name'], '臺北', '最近的臺鐵站');
    $legs = custom_resolve_legs([['mode' => 'tra', 'from_id' => '1000', 'to_id' => '1010']]);
    eq([$legs[0]['mode'], $legs[0]['stops'][0]['name'], $legs[0]['stops'][1]['name']], ['tra', '臺北', '萬華']);
    $err = null;
    try {
        custom_resolve_legs([['mode' => 'thsr', 'from_id' => 'nope', 'to_id' => '1000']]);
    } catch (AppError $e) {
        $err = $e->getMessage();
    }
    check(str_contains((string) $err, '高鐵'), '找不到車站：說清楚（' . $err . '）');
}
