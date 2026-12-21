<?php
// 路線規劃：整理 TDX 旅運規劃回應、轉乘時間、大家常這樣走、Polyline
require_once LIB_DIR . '/maas.php';
require_once LIB_DIR . '/trip_patterns.php';

function test_parse_response()
{
    $js = maas_parse_response(maas_fixture());
    eq(count($js), 2);
    $a = $js[0];
    eq([$a['depart'], $a['arrive'], $a['duration'], $a['transfers'], $a['fare'], $a['walk_m']], ['2026-11-25T08:05:00+08:00', '2026-11-25T08:42:00+08:00', 2220, 1, 35, 730]);
    eq(array_column($a['legs'], 'mode'), ['walk', 'bus', 'walk', 'station', 'metro', 'walk']);
    eq([$a['legs'][3]['name'], $a['legs'][4]['color'], $a['legs'][1]['color']], ['進站', '#0070BD', null], '出口到月台叫「進站」；捷運用路線色、公車用 App 的顏色');
    eq($a['legs'][1]['via'], [['name' => '臺大醫院', 'time' => '2026-11-25T08:24:00+08:00', 'lat' => 25.042, 'lon' => 121.519]]);
    eq(count($a['legs'][1]['geometry']), 3, '沒有形狀：上車站、沿途、下車站連起來');
    eq(maas_transfer_slack($a), 2.0, '西門下車到捷運發車 6 分，扣掉走路 4 分（含進站）');
    eq($js[1]['modes'], ['bus']);
}

function test_classify()
{
    eq(maas_classify('transit', ['mode' => 'Bus', 'name' => '捷運公館站'], ''), 'bus', '公車路線名稱有「捷運」也不會誤判');
    eq(maas_classify('transit', ['mode' => 'Rail', 'name' => '區間 1234'], '臺鐵'), 'tra');
    eq(maas_classify('transit', ['category' => 'HSR'], ''), 'thsr');
}

function test_plan_and_popular()
{
    reset_state();
    fake_http(sample_tdx() + ['api/maas/routing' => maas_fixture()]);
    run_seed([]);
    $res = maas_plan([25.0145, 121.5343], [25.0478, 121.5170], null, false, 5);
    eq(count($res['journeys']), 2);
    eq($res['query']['depart'], '2026-11-25T08:05:00', '現在 08:00，往後推 5 分鐘');
    $from = ['lat' => 25.0145, 'lon' => 121.5343];
    $to = ['lat' => 25.0478, 'lon' => 121.5170];
    check(trip_record($from, $to, $res['journeys'][0]), '記下選擇');
    trip_record(['lat' => 25.0150, 'lon' => 121.5348], $to, $res['journeys'][0]);  // 起點差一點點：算同一種走法
    trip_record($from, $to, $res['journeys'][1]);
    $pop = trip_popular($from, $to);
    eq([count($pop), $pop[0]['times'], $pop[0]['minutes'], $pop[0]['rides'][0]['line'], $pop[0]['rides'][1]['line']], [2, 2, 37, '307', '板南線']);
    eq(trip_popular(['lat' => 24.0, 'lon' => 121.0], $to), [], '別的地方出發的不算');
}

function test_polyline()
{
    eq(decode_google('_p~iF~ps|U_ulLnnqC_mqNvxq`@'), [[-120.2, 38.5], [-120.95, 40.7], [-126.453, 43.252]]);
    eq(decode_any('_p~iF~ps|U_ulLnnqC_mqNvxq`@'), [], '不在臺灣的座標不要');
    eq(decode_any([[25.0, 121.5], [25.1, 121.6]]), [[121.5, 25.0], [121.6, 25.1]]);
    eq(decode_any(['type' => 'LineString', 'coordinates' => [[121.5, 25.0], [121.6, 25.1]]]), [[121.5, 25.0], [121.6, 25.1]]);
}

function test_leg_shapes()
{
    require_once LIB_DIR . '/legshape.php';
    reset_state();
    // 公車：TDX 路線形狀沿著上車站 → 沿途 → 下車站切出來（一條 L 形的路）
    fake_http(['v2/Bus/Shape/City/Taipei/307' => [['RouteName' => ['Zh_tw' => '307'], 'Direction' => 0,
        'Geometry' => 'LINESTRING(121.530 25.010, 121.530 25.020, 121.540 25.020, 121.550 25.020)']],
        'routed-foot/route/v1/driving/' => ['routes' => [['geometry' => ['coordinates' => [[121.5, 25.0], [121.5005, 25.0008], [121.501, 25.001]]]]]]]);
    $leg = ['mode' => 'bus', 'line' => '307', 'from' => ['lat' => 25.012, 'lon' => 121.5301], 'to' => ['lat' => 25.0201, 'lon' => 121.548],
        'via' => [['name' => '轉角', 'lat' => 25.0199, 'lon' => 121.5335]]];
    $line = leg_shape($leg);
    check(count($line) >= 5, '沿著路線轉彎：' . json_encode($line));
    check(in_array([121.53, 25.02], $line, true), '經過轉角');
    eq(nearest_city(25.03, 121.52), 'Taipei');
    $walk = leg_shape(['mode' => 'walk', 'from' => ['lat' => 25.0, 'lon' => 121.5], 'to' => ['lat' => 25.001, 'lon' => 121.501]]);
    eq(count($walk), 3, '步行用 OSRM 道路路徑');
}

function test_transit_without_line_becomes_walk_or_bike()
{
    $sec = fn($type, $mode, $from, $to, $t0, $t1, $extra = []) => ['type' => $type, 'transport' => ['mode' => $mode],
        'departure' => ['time' => "2026-11-25T$t0:00", 'place' => ['name' => $from[0], 'location' => ['lat' => $from[1], 'lng' => $from[2]]]],
        'arrival' => ['time' => "2026-11-25T$t1:00", 'place' => ['name' => $to[0], 'location' => ['lat' => $to[1], 'lng' => $to[2]]]]] + $extra;
    $j = maas_parse_journey(['sections' => [
        $sec('transit', 'Transit', ['', 25.000, 121.500], ['站A', 25.012, 121.500], '08:00', '08:07'),
        $sec('transit', 'Bus', ['站A', 25.012, 121.500], ['站B', 25.05, 121.52], '08:10', '08:30', ['transport' => ['mode' => 'Bus', 'shortName' => '1826', 'name' => '1826']]),
    ]], 0);
    eq([$j['legs'][0]['mode'], $j['legs'][0]['name']], ['bike', ''], '1.7 公里 7 分鐘：是騎車，不是站內步行');
}

function test_plan_falls_back_when_tdx_has_no_route()
{
    reset_state();
    // 清晨查到的方案是隔天（11/26）早上的車（r12：時間範圍會檢查日期，假資料的日期要跟查詢的一樣）
    $next = json_decode(str_replace('2026-11-25T', '2026-11-26T', json_encode(maas_fixture())), true);
    $morning = fn($url) => str_contains(urldecode($url), 'depart=2026-11-26T04:30') ? $next : ['__status' => 404, 'body' => '{"message":"no route"}'];
    $calls = fake_http(sample_tdx() + ['api/maas/routing' => $morning]);
    $late = new DateTimeImmutable('2026-11-25T22:50:00+08:00');
    $res = maas_plan([25.0145, 121.5343], [22.6273, 120.3014], $late, false, 5, ['bike' => true]);
    eq([count($res['journeys']), $res['query']['depart'], $res['query']['first_mile_mode']], [2, '2026-11-26T04:30:00', '0'], '騎車、走路都找不到，改從清晨首班車找');
    eq($res['warnings'][0], '今晚已經沒有車可以到，下面是明天（11/26）清晨首班車起的班次');
    eq(count(array_filter((array) $calls, fn($u) => str_contains($u, 'maas/routing'))) >= 3, true);
    eq(maas_next_morning(new DateTimeImmutable('2026-11-26T01:10:00+08:00'))->format('Y-m-d H:i'), '2026-11-26 04:30', '凌晨：今天清晨');
    eq(maas_next_morning(new DateTimeImmutable('2026-11-26T23:10:00+08:00'))->format('Y-m-d H:i'), '2026-11-27 04:30', '深夜：明天清晨');
    eq(maas_next_morning(new DateTimeImmutable('2026-11-26T14:00:00+08:00')), null);
    // 邊界：20:59 還不改、21:00 改查明天；04:59 查今天清晨、05:00 不改（照原本時間查）；00:01 是今天清晨
    eq(maas_next_morning(new DateTimeImmutable('2026-11-26T20:59:00+08:00')), null, '20:59');
    eq(maas_next_morning(new DateTimeImmutable('2026-11-26T21:00:00+08:00'))->format('Y-m-d H:i'), '2026-11-27 04:30', '21:00');
    eq(maas_next_morning(new DateTimeImmutable('2026-11-26T23:59:00+08:00'))->format('Y-m-d H:i'), '2026-11-27 04:30', '23:59 跨日');
    eq(maas_next_morning(new DateTimeImmutable('2026-11-27T00:01:00+08:00'))->format('Y-m-d H:i'), '2026-11-27 04:30', '00:01 凌晨');
    eq(maas_next_morning(new DateTimeImmutable('2026-11-27T04:59:00+08:00'))->format('Y-m-d H:i'), '2026-11-27 04:30', '04:59');
    eq(maas_next_morning(new DateTimeImmutable('2026-11-27T05:00:00+08:00')), null, '05:00');

    reset_state();
    fake_http(sample_tdx() + ['api/maas/routing' => ['__status' => 404, 'body' => '{}']]);
    $err = null;
    try {
        maas_plan([25.0145, 121.5343], [25.0170, 121.5370], null, false, 5);
    } catch (AppError $e) {
        $err = $e->getMessage();
    }
    eq(str_starts_with((string) $err, '起點和終點只相距約'), true, '很近的話叫你走路');
    try {
        maas_plan([25.0145, 121.5343], [22.6273, 120.3014], null, false, 5);
    } catch (AppError $e) {
        $err = $e->getMessage();
    }
    eq(str_starts_with($err, '找不到大眾運輸路線'), true);
}

function test_walk_journey()
{
    reset_state();
    fake_http(['routing.openstreetmap.de/routed-foot' => ['routes' => [['distance' => 1440.0, 'geometry' => ['coordinates' => [[121.5343, 25.0145], [121.53, 25.02], [121.517, 25.0478]]]]]]]);
    require_once LIB_DIR . '/walk.php';
    $w = walk_journey([25.0145, 121.5343], [25.0478, 121.5170], null, false, '公館', '臺北車站');
    eq([$w['duration'], $w['walk_m'], count($w['legs'][0]['geometry']), $w['legs'][0]['from']['name'], $w['estimated']], [1200, 1440, 3, '公館', false],
        '1440 公尺、每秒 1.2 公尺 → 20 分');
    reset_state();
    fake_http([]);
    $e = walk_journey([25.0145, 121.5343], [25.0478, 121.5170], null, false);
    eq([$e['estimated'], count($e['legs'][0]['geometry'])], [true, 2], '算不到路：直線估算');
    eq(walk_journey([25.0, 121.5], [22.6, 120.3], null, false), null, '太遠不走路');
}

function test_metro_legs_tagged()
{
    reset_state();
    fake_http(sample_tdx());
    run_seed([]);
    $js = [['legs' => [['mode' => 'metro', 'line' => '板南線', 'name' => '', 'from' => ['lat' => 25.04, 'lon' => 121.51]],
        ['mode' => 'metro', 'line' => 'R', 'name' => '', 'from' => ['lat' => 25.04, 'lon' => 121.51]], ['mode' => 'bus', 'line' => '307']]]];
    journeys_tag_metro($js);
    eq([$js[0]['legs'][0]['metro'] ?? null, $js[0]['legs'][1]['metro'] ?? null, isset($js[0]['legs'][2]['metro'])],
        [['operator' => 'TRTC', 'line' => 'BL'], ['operator' => 'TRTC', 'line' => 'R'], false]);
}
