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
    eq($a['legs'][1]['via'], [['name' => '臺大醫院', 'time' => '2026-11-25T08:24:00+08:00']]);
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
