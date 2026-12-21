<?php
// OpenStreetMap 軌道形狀：Overpass 回應整理成路線、接起分段的軌道、沒有班距的輕軌用推估
require_once LIB_DIR . '/metro.php';

function osm_way(array $pts): array
{
    return ['type' => 'way', 'role' => '', 'geometry' => array_map(fn($p) => ['lon' => $p[0], 'lat' => $p[1]], $pts)];
}

function test_parse_and_chain()
{
    $data = ['elements' => [
        ['type' => 'relation', 'tags' => ['network' => '臺北捷運', 'name' => '臺北捷運板南線：頂埔 → 南港展覽館', 'ref' => 'BL'], 'members' => [
            osm_way([[121.50, 25.04], [121.51, 25.04]]),
            osm_way([[121.52, 25.045], [121.51, 25.04]]),   // 方向相反也要接起來
            ['type' => 'node', 'role' => 'stop', 'lat' => 25.04, 'lon' => 121.5],
            ['type' => 'way', 'role' => 'platform', 'geometry' => [['lon' => 121.5, 'lat' => 25.04], ['lon' => 121.5001, 'lat' => 25.04]]]]],
        ['type' => 'relation', 'tags' => ['network' => '臺北捷運', 'name' => '臺北捷運淡水信義線'], 'members' => [osm_way([[121.517, 25.046], [121.518, 25.03]])]],
        ['type' => 'relation', 'tags' => ['network' => '臺鐵', 'name' => '西部幹線', 'ref' => 'BL'], 'members' => [osm_way([[121.0, 25.0], [121.1, 25.0]])]],
    ]];
    $shapes = osm_parse_routes('TRTC', $data);
    eq(array_column($shapes, 'LineID'), ['BL', 'R'], '用 ref 或線名對到路線；不是北捷的不要');
    eq($shapes[0]['Geometry'], 'LINESTRING(121.5 25.04, 121.51 25.04, 121.52 25.045)');
}

function test_light_rail_without_s2s()
{
    $p = fn($lon, $lat) => ['PositionLon' => $lon, 'PositionLat' => $lat];
    $stations = [['StationID' => 'V01', 'StationName' => ['Zh_tw' => '紅樹林'], 'StationPosition' => $p(121.459, 25.154)],
        ['StationID' => 'V02', 'StationName' => ['Zh_tw' => '竿蓁林'], 'StationPosition' => $p(121.452, 25.157)],
        ['StationID' => 'V03', 'StationName' => ['Zh_tw' => '淡金鄧公'], 'StationPosition' => $p(121.448, 25.163)]];
    $sol = [['LineID' => 'V', 'Stations' => [['Sequence' => 2, 'StationID' => 'V02'], ['Sequence' => 1, 'StationID' => 'V01'], ['Sequence' => 3, 'StationID' => 'V03']]]];
    $m = metro_build_model('NTDLRT', $stations, [], [], [], [], [], $sol);
    eq(count($m['patterns']), 2, '兩個方向');
    $f = $m['patterns'][0];
    eq([$f['headsign'], $f['line_name'], $f['assumed_bands']], ['淡金鄧公', '淡海輕軌綠山線', true]);
    eq($f['bands'][2], [[21600, 86400, 900]], '預設每 15 分鐘一班');
    check($f['offsets'][1][0] >= 60 && $f['offsets'][1][0] < 300, '依距離推估站間時間：' . $f['offsets'][1][0]);
}

function test_bad_hop_and_missing_station()
{
    $d = metro_fixture();
    $d['s2s'][0]['TravelTimes'][1]['RunTime'] = 0;                 // 站間時間不合理 → 用距離推估，不再整條丟掉
    $d['s2s'][1]['TravelTimes'][2]['ToStationID'] = 'BL04';
    $stations = array_slice($d['stations'], 0, 4);
    $m = metro_build_model('TYMC', $stations, $d['s2s'], $d['frequency'], $d['lines'], []);
    eq(count($m['patterns']), 2);
    check($m['patterns'][0]['offsets'][2][0] > 150, '補上推估的時間');
}
