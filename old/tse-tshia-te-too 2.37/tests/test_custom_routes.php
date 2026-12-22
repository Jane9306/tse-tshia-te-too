<?php
// 使用者自訂路線：檢查、估算時間、存進資料庫、附近的人看得到、隱藏、刪除
require_once LIB_DIR . '/custom_routes.php';
require_once LIB_DIR . '/legshape.php';

function custom_setup(): void
{
    reset_state();
    fake_http(sample_tdx());
    run_seed([]);
    if (custom_routes_ensure()) {  // 同一個測試檔共用資料庫：清掉上一個測試存的路線
        db()->exec('DELETE FROM custom_route');
        db()->exec('DELETE FROM custom_route_leg');
    }
    // 多一個 YouBike 站（西門）和紅線的下一站，才組得出完整的路線
    db()->exec("INSERT OR REPLACE INTO bike_station (station_id, city, name_zh, search, capacity, lat, lng) VALUES ('TPE500111002', 'Taipei', 'YouBike2.0_捷運西門站', '捷運西門站', 20, 25.0421, 121.5083)");
    db()->exec("INSERT OR REPLACE INTO metro_station (station_id, operator_id, code, name_zh, search, light_rail, lat, lng) VALUES ('TRTC-R09', 'TRTC', 'R09', '台大醫院', '台大醫院', 0, 25.0417, 121.5163)");
    db()->exec("INSERT OR REPLACE INTO metro_line_station (line_id, sequence, station_id, run_time) VALUES ('TRTC-R', 2, 'TRTC-R09', 100)");
}

function test_custom_options_from_db()
{
    custom_setup();
    $bus = custom_bus_stops('TPE10132');
    eq([$bus['name'], count($bus['directions']), $bus['directions'][0]['stops'][0]['name'], $bus['directions'][0]['headsign']], ['307', 2, '公館', '臺大醫院']);
    $bl = custom_metro_stations('TRTC-BL');
    eq([$bl['name'], array_column($bl['stations'], 'name')], ['板南線', ['西門', '台北車站']]);
    $bikes = custom_bikes_near(25.0146, 121.5345);
    eq([count($bikes), $bikes[0]['id']], [1, 'TPE500101001'], '公館附近只有一個 YouBike 站（西門太遠）');
    eq(array_column(custom_bikes_search('西門'), 'id'), ['TPE500111002']);
    check(count(custom_metro_lines()) >= 2, '捷運路線清單');
}

function test_custom_validation()
{
    custom_setup();
    $bad = function (array $legs, string $want) {
        try {
            custom_resolve_legs($legs);
            check(false, "應該要擋：$want");
        } catch (AppError $e) {
            check(str_contains($e->getMessage(), $want), $e->getMessage());
            eq($e->status, 400);
        }
    };
    $bad([], '1 到');
    $bad([['mode' => 'bus', 'route_id' => 'TPE10132', 'direction' => 0, 'from_id' => 'TPE2', 'to_id' => 'TPE1']], '先經過上車站');
    $bad([['mode' => 'bus', 'route_id' => 'TPE10132', 'direction' => 5, 'from_id' => 'TPE1', 'to_id' => 'TPE2']], '沒有這個方向');
    $bad([['mode' => 'metro', 'line_id' => 'TRTC-BL', 'from_id' => 'TRTC-BL11', 'to_id' => 'TRTC-R10']], '不在 板南線');
    $bad([['mode' => 'bike', 'from_id' => 'TPE500101001', 'to_id' => 'TPE500101001']], '不一樣');
    $bad([['mode' => 'taxi', 'from_id' => 'a', 'to_id' => 'b']], 'YouBike、公車、捷運、臺鐵或高鐵');
    $bad(array_fill(0, 7, ['mode' => 'bike', 'from_id' => 'TPE500101001', 'to_id' => 'TPE500111002']), '1 到 6');
}

function test_custom_journey_times()
{
    custom_setup();
    // 公館騎 YouBike 到西門 → 板南線西門到台北車站 → 換淡水信義線到台大醫院
    $legs = custom_resolve_legs([
        ['mode' => 'bike', 'from_id' => 'TPE500101001', 'to_id' => 'TPE500111002'],
        ['mode' => 'metro', 'line_id' => 'TRTC-BL', 'from_id' => 'TRTC-BL11', 'to_id' => 'TRTC-BL12'],
        ['mode' => 'metro', 'line_id' => 'TRTC-R', 'from_id' => 'TRTC-R10', 'to_id' => 'TRTC-R09'],
    ]);
    $o = ['name' => '台大', 'lat' => 25.0140, 'lon' => 121.5350];
    $d = ['name' => '台大醫院', 'lat' => 25.0417, 'lon' => 121.5163];
    $t0 = wed_0800()->getTimestamp();
    $j = custom_journey(['id' => 'abc', 'legs' => $legs], $o, $d, $t0);
    eq(array_column($j['legs'], 'mode'), ['walk', 'bike', 'walk', 'wait', 'metro', 'station', 'wait', 'metro']);
    eq([$j['transfers'], $j['modes'], $j['source'], $j['legs'][1]['from']['name']], [2, ['bike', 'metro', 'metro'], 'custom', '捷運公館站(2號出口)']);
    eq($j['legs'][5]['name'], '轉乘', '台北車站板南線換淡水信義線：同名車站，算站內轉乘');
    eq($j['legs'][4]['duration'], 90, '西門到台北車站：TDX 站間行駛 90 秒');
    eq($j['legs'][3]['duration'], 120, '星期三 8 點尖峰：捷運 4 分一班，等一半');
    // 每一段接得起來，總時間 = 各段加總
    $sum = 0;
    foreach ($j['legs'] as $k => $l) {
        $sum += $l['duration'];
        if ($k) {
            eq($l['from']['time'], $j['legs'][$k - 1]['to']['time'], "第 $k 段接續上一段");
        }
    }
    eq([$j['duration'], $j['depart'], strtotime($j['arrive']) - strtotime($j['depart'])], [$sum, '2026-11-25T08:00:00+08:00', $sum]);
    // 指定 09:00 抵達：往回推
    $a = custom_journey(['id' => 'abc', 'legs' => $legs], $o, $d, $t0 + 3600, true);
    check(strtotime($a['arrive']) <= $t0 + 3600 + 60 && strtotime($a['arrive']) >= $t0 + 3600 - 300, '抵達時間在 9 點前後：' . $a['arrive']);
}

function test_custom_save_find_hide_delete()
{
    custom_setup();
    $legs = custom_resolve_legs([['mode' => 'bus', 'route_id' => 'TPE10132', 'direction' => 0, 'from_id' => 'TPE1', 'to_id' => 'TPE2']]);
    $o = ['name' => '公館', 'lat' => 25.0145, 'lon' => 121.5343];
    $d = ['name' => '臺大醫院', 'lat' => 25.0420, 'lon' => 121.5190];
    $a = custom_save($o, $d, $legs, 'session-aaaa-1111');
    eq([strlen($a['id']), $a['existing']], [10, false]);
    $b = custom_save(['name' => '公館附近', 'lat' => 25.0150, 'lon' => 121.5350], $d, $legs, 'session-bbbb-2222');
    eq([$b['id'], $b['existing']], [$a['id'], true], '附近同樣的搭法：不重複存，次數加一');
    $found = custom_find(['lat' => 25.0160, 'lon' => 121.5330], ['lat' => 25.0410, 'lon' => 121.5180]);
    eq([count($found), $found[0]['saved'], $found[0]['legs'][0]['line_name']], [1, 2, '307'], '600 公尺內的起訖點找得到');
    eq(custom_find(['lat' => 24.9, 'lon' => 121.5], $d), [], '別的地方出發找不到');
    check(custom_mark_used($a['id']), '記一次使用');
    eq(custom_load($a['id'])['used'], 1);
    // 後台隱藏：大家看不到，後台清單還在
    check(custom_set_hidden($a['id'], true), '隱藏');
    eq(custom_find($o, $d), []);
    eq(custom_admin_list()[0]['hidden'], true);
    custom_set_hidden($a['id'], false);
    // 只有存的人能刪
    try {
        custom_delete_own($a['id'], 'session-bbbb-2222-other');
        check(false, '別人不能刪');
    } catch (AppError $e) {
        eq($e->status, 403);
    }
    check(custom_delete_own($a['id'], 'session-aaaa-1111'), '本人刪除');
    eq([custom_load($a['id'], true), db_query('SELECT COUNT(*) AS n FROM custom_route_leg')[0]['n']], [null, 0]);
}

function test_custom_save_limit()
{
    custom_setup();
    $legs = custom_resolve_legs([['mode' => 'bus', 'route_id' => 'TPE10132', 'direction' => 0, 'from_id' => 'TPE1', 'to_id' => 'TPE2']]);
    for ($i = 0; $i < CUSTOM_SAVES_PER_DAY; $i++) {
        custom_save(['name' => 'a', 'lat' => 22 + $i * 0.1, 'lon' => 120.5], ['name' => 'b', 'lat' => 25, 'lon' => 121.5], $legs, 'session-spam-0001');
    }
    try {
        custom_save(['name' => 'a', 'lat' => 25.3, 'lon' => 121.5], ['name' => 'b', 'lat' => 25, 'lon' => 121.5], $legs, 'session-spam-0001');
        check(false, '一天存太多要擋');
    } catch (AppError $e) {
        eq($e->status, 429);
    }
}
