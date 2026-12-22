<?php
// 建資料庫（假的 TDX 資料）→ 搜尋、附近站點、合併公車站
require_once LIB_DIR . '/places.php';

function test_seed_builds_tables()
{
    fake_http(sample_tdx());
    $log = run_seed();
    check(str_contains($log, '完成'), "沒有跑完：$log");
    $n = fn($t) => (int) db_query("SELECT COUNT(*) AS n FROM $t")[0]['n'];
    eq([$n('tra_station'), $n('thsr_station'), $n('metro_station'), $n('bus_route'), $n('bus_stop'), $n('bike_station')], [2, 1, 3, 2, 4, 1]);
    $hub = db_query("SELECT * FROM transfer_hub WHERE hub_id = 'hub-tra-1000'")[0];
    eq([$hub['name_zh'], (int) $hub['member_count']], ['臺北站區', 4], '台北車站站區');
    $path = db_query("SELECT * FROM transfer_path WHERE from_id = 'metro:TRTC:BL12' AND to_id = 'metro:TRTC:R10'")[0];
    eq([(int) $path['walk_time'], $path['source']], [180, 'TDX'], '捷運官方轉乘時間');
    $bike = db_query('SELECT name_zh, capacity FROM bike_station')[0];
    eq([$bike['name_zh'], (int) $bike['capacity']], ['捷運公館站(2號出口)', 28], 'YouBike 站名去掉前綴');
    $ls = db_query("SELECT run_time FROM metro_line_station WHERE line_id = 'TRTC-BL' ORDER BY sequence");
    eq(array_map(fn($r) => $r['run_time'] === null ? null : (int) $r['run_time'], $ls), [90, null], '站間行駛時間');
    $fl = db_query('SELECT * FROM metro_first_last')[0];
    eq([$fl['destination'], $fl['service_day'], $fl['first_time'], $fl['last_time']], ['南港展覽館', '平日', '06:02', '00:00']);
    $exit = db_query('SELECT * FROM metro_exit')[0];
    eq([$exit['exit_id'], (int) $exit['elevator'], (int) $exit['escalator'], (int) $exit['stair']], ['M3', 1, 1, 0]);
    $hours = db_query('SELECT * FROM bus_service_hours')[0];
    eq([$hours['first_time'], $hours['last_time'], (float) $hours['headway']], ['05:30', '22:30', 10.0]);
    eq($n('place'), 2 + 1 + 3 + 1 + 4 + 1, '搜尋表：各站點 + 1 個站區');
    // 第二次啟動：最近做過的步驟會跳過，不會再呼叫 TDX
    $calls = fake_http(sample_tdx());
    run_seed();
    eq(count($calls), 0, '第二次不該再打 TDX');
}

function test_search_orders_and_merges()
{
    fake_http(sample_tdx());
    run_seed();
    $places = search_places('台北車站');
    eq(array_column(array_slice($places, 0, 3), 'kind'), ['thsr', 'tra', 'metro'], '高鐵、臺鐵、捷運的順序');
    $metro = $places[2];
    eq([$metro['name'], $metro['lines']], ['台北車站', ['板南線', '淡水信義線']], '捷運台北車站合成一個，兩條線都列出');
    check(in_array('hub', array_column($places, 'kind'), true), '站區也找得到');
    $gg = search_places('公館');
    $bus = array_values(array_filter($gg, fn($p) => $p['kind'] === 'bus'));
    eq(count($bus), 1, '公館的三個站牌合成一站');
    eq($bus[0]['lines'], ['0東', '307'], '路線排序');
    check(str_starts_with($bus[0]['id'], 'busgroup:公館@'), '合併後的代碼');
    [$place, $ids] = bus_group($bus[0]['id']);
    sort($ids);
    eq($ids, ['TPE1', 'TPE3', 'TPE4'], '合併站裡的站牌');
    eq(search_places('臺北')[0]['kind'], 'thsr', '臺、台都找得到');
    $nick = search_places('北車');
    eq(array_column(array_slice($nick, 0, 3), 'kind'), ['thsr', 'tra', 'metro'], '「北車」→ 台北車站');
    check(in_array('公館', array_column(search_places('台大'), 'name'), true), '「台大」→ 公館');
}

function test_same_name_prefers_reference_area()
{
    // 驗收單 P1：「市政府」先出現臺中；同名的站要先列起點（或地圖中心）那個生活圈的，並標出系統、站碼、縣市
    fake_http(sample_tdx());
    run_seed();
    $ins = 'INSERT INTO place (id, name, kind, operator, line_names, city, hub_id, lat, lng, search) VALUES (?, ?, ?, ?, ?, ?, NULL, ?, ?, ?)';
    db_query($ins, ['metro:TMRT:G8', '市政府', 'metro', '臺中捷運', '綠線', '', 24.1617, 120.6469, '市政府']);
    db_query($ins, ['metro:TRTC:BL18', '市政府', 'metro', '臺北捷運', '板南線', '', 25.0412, 121.5652, '市政府']);
    $tp = search_places('市政府', 8, 25.0330, 121.5430);  // 起點在臺北
    eq([$tp[0]['operator'], $tp[0]['codes'], $tp[0]['city_name']], ['臺北捷運', ['BL18'], '臺北市'], '在臺北查：北捷 BL18 在前面');
    $tc = search_places('市政府', 8, 24.1480, 120.6740);  // 起點在臺中
    eq([$tc[0]['operator'], $tc[0]['codes'], $tc[0]['city_name']], ['臺中捷運', ['G8'], '臺中市'], '在臺中查：中捷 G8 在前面');
    $nick = search_places('北車', 8, 24.1480, 120.6740);
    eq(array_column(array_slice($nick, 0, 3), 'kind'), ['thsr', 'tra', 'metro'], '完全相同的級別不會被生活圈蓋過：在臺中查「北車」還是台北車站');
    eq($nick[2]['codes'], ['BL12', 'R10'], '捷運台北車站兩個站碼都列');
}

function test_station_name_parts()
{
    eq(station_name_parts('中正紀念堂站_G10_R08'), ['name' => '中正紀念堂', 'codes' => ['G10', 'R08']]);
    eq(station_name_parts('板橋_BL07'), ['name' => '板橋', 'codes' => ['BL07']]);
    eq(station_name_parts('南港展覽館 B1'), ['name' => '南港展覽館 B1', 'codes' => []], '空白隔開的（公車站牌、出口）不拆');
    eq(station_name_parts('台北101/世貿'), ['name' => '台北101/世貿', 'codes' => []], '一般站名不動');
    eq(station_name_parts('捷運公館站(2號出口)'), ['name' => '捷運公館站(2號出口)', 'codes' => []]);
    eq(station_name_parts('松山機場'), ['name' => '松山機場', 'codes' => []]);
}

function test_nearby_and_view()
{
    fake_http(sample_tdx());
    run_seed();
    $near = nearby_places(25.0146, 121.5343, 300);
    eq(array_column($near, 'kind'), ['bus', 'bike'], '公館附近');
    check($near[0]['distance'] < 50, '距離');
    $view = places_in_view(121.50, 25.03, 121.53, 25.05, ['tra', 'thsr', 'metro']);
    eq(count($view['places']), 4, '畫面裡：臺鐵 2、高鐵 1、捷運台北車站（合併）……西門');
    $place = get_place('metro:TRTC:BL12');
    eq([$place['name'], $place['hub_id']], ['台北車站', 'hub-tra-1000']);
}

function test_normalize()
{
    eq(normalize('臺北車站'), '台北');
    eq(normalize('ＢＬ１２ 站'), 'bl12');
    eq(normalize('板橋站'), '板橋');
    eq(normalize('站'), '站');
}

function test_temporary_errors_retry_soon()
{
    reset_state();
    $n = 0;
    $fail = function () use (&$n) {
        $n++;
        throw new AppError('TDX 每分鐘 5 次的額度暫時用完了', 503);
    };
    foreach ([1, 2] as $_) {
        try {
            cache_get('t:quota', 60, $fail, ['error_ttl' => 6 * 3600]);
        } catch (AppError $e) {
        }
    }
    eq($n, 1, '60 秒內不重試');
    $path = cache_path('t:quota');
    $e = unserialize(file_get_contents($path));
    $e['et'] -= 61;  // 假裝過了 61 秒
    file_put_contents($path, serialize($e));
    cache_forget_memory();
    try {
        cache_get('t:quota', 60, $fail, ['error_ttl' => 6 * 3600]);
    } catch (AppError $e) {
    }
    eq($n, 2, '額度用完是暫時的：61 秒後就再試，不會等 6 小時');
    eq(array_map('intval', [cache_error_ttl(404, 21600), cache_error_ttl(503, 21600), cache_error_ttl(502, 30)]), [21600, 60, 30]);
}
