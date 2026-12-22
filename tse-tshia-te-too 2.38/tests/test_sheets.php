<?php
// 路線詳細頁、車站看板、北捷擁擠度
require_once LIB_DIR . '/boards.php';
require_once LIB_DIR . '/seed.php';
require_once __DIR__ . '/test_open_bus.php';

function test_crowd_parse()
{
    $rows = trtc_parse_crowd([
        ['TrainNumber' => '132', 'CNL' => '013/014', 'CID' => '1', 'StationID' => 'r11', 'Cart1L' => '1', 'Cart2L' => '2', 'Cart3L' => '4',
            'Cart4L' => '1', 'Cart5L' => '1', 'Cart6L' => '9', 'utime' => '2022-11-09 14:38:19'],
        ['TrainNumber' => '198,129', 'CID' => '1', 'DU' => '下行', 'StationID' => 'BR20', 'Car1' => '1', 'Car2' => '3', 'Car3' => '1', 'Car4' => '1'],
        ['TrainNumber' => '1', 'StationID' => '', 'Car1' => '1'],
    ]);
    eq(count($rows), 2);
    eq([$rows[0]['station'], $rows[0]['cars']], ['R11', [1, 2, 4, 1, 1, 4]], '站號轉大寫、等級限制在 1～4');
    eq($rows[1]['cars'], [1, 3, 1, 1], '文湖線 4 節車廂');
}

function test_attach_crowd()
{
    $st = fn($ids) => array_map(fn($id) => ['id' => $id], $ids);
    $dirs = [
        ['stations' => $st(['R10', 'R11', 'R12']), 'trains' => [['pos' => 1.0, 'at' => true, 'next' => 1, 'crowd' => null]]],
        ['stations' => $st(['R12', 'R11', 'R10']), 'trains' => [['pos' => 0.6, 'at' => false, 'next' => 1, 'crowd' => null]]],
    ];
    metro_attach_crowd($dirs, [['station' => 'R11', 'cid' => '2', 'cars' => [3, 3, 3, 3, 3, 3]]]);
    eq($dirs[0]['trains'][0]['crowd'], [3, 3, 3, 3, 3, 3], 'CID 2 是往站號大的方向');
    eq($dirs[1]['trains'][0]['crowd'], null);
}

function test_bus_sheet_open_data()
{
    reset_state();
    fake_http(sample_tdx());
    fake_open_bus();
    $s = bus_sheet('Taipei', 'TPE10132', '307');
    eq([$s['route'], $s['source'], count($s['directions'])], ['307', 'open', 2]);
    $d0 = $s['directions'][0];
    eq([$d0['headsign'], array_column($d0['stops'], 'seconds')], ['臺北車站', [null, 45, 300]]);
    eq($d0['stops'][1]['buses'], [['plate' => 'EAL-0001', 'at' => true, 'speed' => 23]], 'r12：時速從開放資料的 GPS 帶進來（不花 TDX）');
    eq($s['directions'][1]['stops'][0]['status'], 3, '末班駛離');
}

function test_metro_line_sheet()
{
    reset_state();
    $d = metro_fixture();
    fake_http(['v2/Rail/Metro/Station/KRTC' => $d['stations'], 'v2/Rail/Metro/S2STravelTime/KRTC' => $d['s2s'],
        'v2/Rail/Metro/Frequency/KRTC' => $d['frequency'], 'v2/Rail/Metro/Line/KRTC' => $d['lines']]);
    $GLOBALS['METRO_BUILD_INLINE'] = true;
    $s = metro_line_sheet('KRTC', 'BL');
    eq([$s['name'], count($s['directions']), $s['directions'][0]['headsign'], $s['directions'][1]['headsign']], ['板南線', 2, '站4', '站1']);
    eq(count($s['directions'][0]['trains']), 3, '同方向三班車');
    foreach ($s['directions'][0]['stations'] as $st) {
        check($st['eta'] === null || $st['eta'] >= 0, '倒數不會是負的');
    }
    eq($s['directions'][0]['stations'][0]['eta'], 0, '起點有車停著');
    eq($s['directions'][0]['stations'][0]['eta_live'], false, '沒有看板：推估的時間，前端只顯示幾分');
}

function test_rail_station_board()
{
    reset_state();
    require_once __DIR__ . '/test_rail.php';
    $routes = tra_fixture();
    fake_http($routes);
    putenv('FAKE_NOW=2026-11-25T23:40:00+08:00');
    $rows = rail_station_board('tra', '1010');
    putenv('FAKE_NOW=2026-11-25T08:00:00+08:00');
    eq(count($rows), 1);
    eq([$rows[0]['time'], $rows[0]['no'], $rows[0]['to'], $rows[0]['est']], ['23:56', '152', '板橋', '23:59']);
}

function test_bus_timetable()
{
    reset_state();
    $r = sample_tdx();
    $r['v2/Bus/Schedule/City/Taipei'][] = ['RouteUID' => 'TPE10785', 'Direction' => 0, 'Timetables' => [
        ['ServiceDay' => ['Saturday' => 1, 'Sunday' => 1], 'StopTimes' => [['StopSequence' => 1, 'DepartureTime' => '23:50']]],
        ['ServiceDay' => ['Saturday' => 1, 'Sunday' => 1], 'StopTimes' => [['StopSequence' => 1, 'DepartureTime' => '00:20']]],
        ['ServiceDay' => ['Saturday' => 1, 'Sunday' => 1], 'StopTimes' => [['StopSequence' => 2, 'DepartureTime' => '06:10'], ['StopSequence' => 1, 'DepartureTime' => '06:00']]]]];
    fake_http($r);
    $t = bus_timetable('Taipei', 'TPE10785');
    eq([$t[0][0]['day'], $t[0][0]['times']], ['假日', ['06:00', '23:50', '00:20']], '起點站的時間；凌晨的排最後');
    $f = bus_timetable('Taipei', 'TPE10132');
    eq(isset($f[0][0]['bands'][0][2]), true, '只有班距的路線：幾點到幾點、幾分一班');
    eq(bus_timetable('Taipei', 'NOPE'), null);
}

function test_bus_timetable_days()
{
    // 驗收單 P1：時刻表預設成星期日——班表的組別名稱看不出星期幾時，前端猜錯。改成每組帶 days
    reset_state();
    $r = sample_tdx();
    $trip = fn($sd, $t) => ['ServiceDay' => $sd, 'StopTimes' => [['StopSequence' => 1, 'DepartureTime' => $t]]];
    $r['v2/Bus/Schedule/City/Taipei'][] = ['RouteUID' => 'TPE777', 'Direction' => 0, 'Timetables' => [
        $trip(['ServiceTag' => '星期日', 'Sunday' => 1], '07:00'),
        $trip(['Monday' => 1, 'Tuesday' => 1, 'Wednesday' => 1, 'Thursday' => 1, 'Friday' => 1], '06:00'),
        $trip(['Saturday' => 1], '06:30'),
        $trip(['ServiceTag' => '週一至週五'], '06:10')]];
    fake_http($r);
    $t = bus_timetable('Taipei', 'TPE777')[0];
    $by = array_column($t, 'days', 'day');
    eq($by['平日'], [1, 2, 3, 4, 5]);
    eq($by['星期日'], [7], '只有 ServiceTag 也要有旗標');
    eq($by['週六'], [6]);
    eq($by['週一至週五'], [1, 2, 3, 4, 5], '「週一至週五」的文字也看得懂');
    eq($t[0]['day'] !== '星期日', true, '星期日不再排第一個');
    eq(service_day_set_from_label('例假日'), [6, 7]);
    eq(service_day_set_from_label('特殊班'), [], '看不出來就不猜');
}

function test_bus_sheet_without_route_id()
{
    // 從行程點「路線動態」只有路線名稱（沒有 RouteUID）：要能用名稱找到路線，不是回「找不到站牌」
    require_once LIB_DIR . '/transit.php';
    $raw = [['RouteUID' => 'TPE999', 'RouteName' => ['Zh_tw' => '0東區'], 'Direction' => 0, 'Stops' => []],
        ['RouteUID' => 'TPE10785', 'RouteName' => ['Zh_tw' => '0東'], 'Direction' => 0, 'Stops' => []]];
    eq(bus_route_uid_by_name($raw, '0東'), 'TPE10785', '名稱完全一樣的優先');
    eq(bus_route_uid_by_name($raw, '不存在'), 'TPE999', '找不到就用第一筆');
    eq(bus_route_uid_by_name([], '0東'), '', '沒有資料');
}

function test_metro_station_board_rows_even_at_night()
{
    // r12.1：點捷運站——每條線、每個方向一列（接下來幾班、下一站、首末班）；深夜沒車也列出來，寫首班、末班已過
    reset_state();
    $d = metro_fixture();
    fake_http(['v2/Rail/Metro/Station/KRTC' => $d['stations'], 'v2/Rail/Metro/S2STravelTime/KRTC' => $d['s2s'],
        'v2/Rail/Metro/Frequency/KRTC' => $d['frequency'], 'v2/Rail/Metro/Line/KRTC' => $d['lines']]);
    $GLOBALS['METRO_BUILD_INLINE'] = true;
    db_run_file(db(), seed_schema_path());
    db_query("DELETE FROM metro_first_last WHERE station_id = 'KRTC-BL02'");
    db_save(db(), 'metro_first_last', ['station_id', 'line_id', 'destination', 'service_day', 'first_time', 'last_time'],
        [['station_id' => 'KRTC-BL02', 'line_id' => 'KRTC-BL', 'destination' => '站4', 'service_day' => '平日', 'first_time' => '06:05', 'last_time' => '00:37']]);
    $b = metro_station_board('KRTC', 'BL02');
    eq(array_column($b['directions'], 'headsign'), ['站1', '站4'], '兩個方向都列');
    $to4 = $b['directions'][1];
    eq([$to4['next'], $to4['first'], $to4['last'], $to4['status']], ['站3', '06:05', '00:37', 'running'], '下一站、這一站的首末班');
    check(count($to4['waits']) >= 2 && count($to4['waits']) <= 3, '接下來兩三班：' . count($to4['waits']));
    check($to4['waits'][0]['seconds'] <= $to4['waits'][1]['seconds'], '照時間排');
    putenv('FAKE_NOW=2026-11-26T02:00:00+08:00');
    reset_state();
    $night = metro_station_board('KRTC', 'BL02');
    putenv('FAKE_NOW=2026-11-25T08:00:00+08:00');
    eq(count($night['directions']), 2, '深夜沒車：方向還是列出來（不會只剩「目前沒有列車資料」）');
    eq([$night['directions'][1]['waits'], $night['directions'][1]['status']], [[], 'closed'], '末班已過');
}

function test_bus_timetable_low_floor_trips()
{
    reset_state();
    $r = sample_tdx();
    $trip = fn($t, $low) => ['ServiceDay' => ['Monday' => 1, 'Tuesday' => 1, 'Wednesday' => 1, 'Thursday' => 1, 'Friday' => 1], 'IsLowFloor' => $low,
        'StopTimes' => [['StopSequence' => 1, 'DepartureTime' => $t]]];
    $r['v2/Bus/Schedule/City/Taipei'][] = ['RouteUID' => 'TPE555', 'Direction' => 0, 'Timetables' => [$trip('05:40', true), $trip('06:00', false), $trip('06:20', true)]];
    fake_http($r);
    $t = bus_timetable('Taipei', 'TPE555')[0][0];
    eq([$t['times'], $t['low']], [['05:40', '06:00', '06:20'], ['05:40', '06:20']], '排低地板公車的班次另外標出來');
}
