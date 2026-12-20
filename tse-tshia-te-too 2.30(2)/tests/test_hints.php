<?php
// 站內、站牌提示：捷運幾號出口最近、公車站牌在哪裡、往哪個方向、在路的哪一邊
require_once LIB_DIR . '/maas.php';
require_once LIB_DIR . '/hints.php';

function hints_setup(): void
{
    reset_state();
    $r = sample_tdx();
    $r['v2/Bus/Stop/City/Taipei'][0]['StopAddress'] = '羅斯福路4段108號前(向東)';
    fake_http($r);
    run_seed([]);
    $ins = db()->prepare('INSERT OR REPLACE INTO metro_exit (station_id, exit_id, name_zh, elevator, escalator, stair, lat, lng) VALUES (?, ?, ?, ?, 1, 1, ?, ?)');
    foreach ([['TRTC-BL11', '1', '出口1', 0, 25.0424, 121.5079], ['TRTC-BL11', '6', '出口6', 1, 25.0418, 121.5060],
        ['TRTC-BL12', 'M8', 'M8出口', 1, 25.0475, 121.5165], ['TRTC-R10', 'M8', 'M8出口', 1, 25.0475, 121.5165]] as $e) {
        $ins->execute($e);
    }
}

function test_exit_names()
{
    eq(array_map('hint_exit_name', ['出口1', '1', '6號出口', 'M3出口', 'm8', '捷運站出口(北)']), ['1 號出口', '1 號出口', '6 號出口', 'M3 出口', 'M8 出口', '捷運站出口(北)']);
}

function test_journey_hints()
{
    hints_setup();
    $js = maas_parse_response(maas_fixture());
    journeys_tag_metro($js);
    journeys_add_hints($js, ['name' => '', 'lat' => 25.0145, 'lon' => 121.5343], ['name' => '', 'lat' => 25.0478, 'lon' => 121.5170]);
    $legs = $js[0]['legs'];
    $bus = array_values(array_filter($legs, fn($l) => $l['mode'] === 'bus'))[0];
    $metro = array_values(array_filter($legs, fn($l) => $l['mode'] === 'metro'))[0];
    eq([$bus['stop_hint']['address'], $bus['stop_hint']['heading'], $bus['stop_hint']['side']], ['羅斯福路4段108號前(向東)', '東', '南'],
        '307 公館站牌：地址、公車往東開、站牌在路的南側（靠右行駛）');
    eq($metro['enter_hint']['name'], '1 號出口', '從西門公車站走過來：1 號出口最近');
    eq($metro['exit_hint']['name'], 'M8 出口', '台北車站出站：離目的地最近的 M8（BL12、R10 同一個出口只算一次）');
    check($metro['exit_hint']['m'] < 100 && $metro['exit_hint']['elevator'], '距離、有電梯');
}

function test_no_exit_for_same_station_transfer()
{
    hints_setup();
    $pt = fn($name, $lat, $lon) => ['name' => $name, 'lat' => $lat, 'lon' => $lon, 'time' => null];
    $j = ['legs' => [
        ['mode' => 'metro', 'line' => '板南線', 'metro' => ['operator' => 'TRTC', 'line' => 'BL'], 'from' => $pt('西門', 25.04205, 121.50807), 'to' => $pt('台北車站', 25.04612, 121.51703)],
        ['mode' => 'station', 'from' => $pt('台北車站', 25.04612, 121.51703), 'to' => $pt('台北車站', 25.04631, 121.51672)],
        ['mode' => 'metro', 'line' => '淡水信義線', 'metro' => ['operator' => 'TRTC', 'line' => 'R'], 'from' => $pt('台北車站', 25.04631, 121.51672), 'to' => $pt('台大醫院', 25.0417, 121.5163)],
    ]];
    $js = [$j];
    journeys_add_hints($js, ['lat' => 25.0417, 'lon' => 121.5055], ['lat' => 25.0417, 'lon' => 121.5163]);
    eq([isset($js[0]['legs'][0]['exit_hint']), isset($js[0]['legs'][2]['enter_hint'])], [false, false], '台北車站板南線換淡水信義線：站內轉乘，不用出站');
    eq($js[0]['legs'][0]['enter_hint']['name'] ?? null, '6 號出口', '從西邊走過來：6 號出口最近');
}

function test_exit_from_tdx_walk_leg()
{
    hints_setup();
    eq([hint_exit_token([['from' => ['name' => '西門'], 'to' => ['name' => '西門站 出口6']]]), hint_exit_token([['to' => ['name' => '台北車站M8出口']]]),
        hint_exit_token([['to' => ['name' => '公館']]])], ['6', 'M8', null]);
    // TDX 的步行段寫「出口6」：就算 1 號比較近，也用 6 號（跟步行路線一致）
    $pt = fn($name, $lat, $lon) => ['name' => $name, 'lat' => $lat, 'lon' => $lon, 'time' => null];
    $js = [['legs' => [
        ['mode' => 'walk', 'from' => $pt('', 25.0430, 121.5090), 'to' => $pt('西門站 出口6', 25.0418, 121.5060)],
        ['mode' => 'metro', 'line' => '板南線', 'metro' => ['operator' => 'TRTC', 'line' => 'BL'], 'from' => $pt('西門', 25.04205, 121.50807), 'to' => $pt('台北車站', 25.04612, 121.51703)],
    ]]];
    journeys_add_hints($js, ['lat' => 25.0430, 'lon' => 121.5090], ['lat' => 25.0476, 'lon' => 121.5167]);
    eq($js[0]['legs'][1]['enter_hint']['name'], '6 號出口');
}
