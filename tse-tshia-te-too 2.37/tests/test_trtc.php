<?php
// 臺北捷運公司 API：回應格式、倒數時間、站名對代碼
require_once LIB_DIR . '/metro.php';

function trow(string $s, string $d, string $cd, string $when = '2026-11-25 07:59:50'): array
{
    return ['TrainNumber' => '', 'StationName' => $s, 'DestinationName' => $d, 'CountDown' => $cd, 'NowDateTime' => $when];
}

function test_extract_json()
{
    $rows = [trow('松山機場站', '南港展覽館站', '列車進站')];
    $before = json_encode($rows, JSON_UNESCAPED_UNICODE) . '<?xml version="1.0"?><soap:Envelope><soap:Body><getTrackInfoResponse /></soap:Body></soap:Envelope>';
    $inside = '<?xml version="1.0"?><soap:Envelope><soap:Body><getTrackInfoResponse><getTrackInfoResult>'
        . htmlspecialchars(json_encode($rows, JSON_UNESCAPED_UNICODE)) . '</getTrackInfoResult></getTrackInfoResponse></soap:Body></soap:Envelope>';
    eq(trtc_extract_json($before), $rows);
    eq(trtc_extract_json($inside), $rows);
}

function test_countdown()
{
    eq([trtc_countdown('列車進站'), trtc_countdown('01:28'), trtc_countdown('1:02:03'), trtc_countdown('末班車已過')], [0.0, 88.0, 3723.0, null]);
}

function test_parse_track()
{
    $rows = [trow('中山國中站', '南港展覽館站', '01:28'), trow('忠孝復興站', '南港展覽館站', '02:00'), trow('大安站', '動物園站', '00:30'),
        trow('國父紀念館站', '南港展覽館站', '03:00'), trow('忠孝復興站', '南港展覽館站', '04:00'), trow('市政府站', '南港展覽館站', '05:00'),
        trow('台北 101/世貿站', '象山站', '列車進站'), trow('臺北車站', '淡水站', '00:45'), trow('某某站', '淡水站', '00:45'),
        trow('淡水站', '象山站', '末班車已過')];
    $out = trtc_parse_track($rows, wed_0800());
    eq(array_map(fn($r) => [$r['station'], $r['dest']], $out), [['BR12', 'BR24'], ['BR10', 'BR24'], ['BR09', 'BR01'], ['BL17', 'BL23'],
        ['BL15', 'BL23'], ['BL18', 'BL23'], ['R03', 'R02'], ['R10', 'R28']]);
    eq([$out[0]['eta'], $out[0]['at'], $out[0]['full']], [88.0, 7 * 3600 + 59 * 60 + 50.0, true]);
}

function test_full_board_replaces_timetable_and_check()
{
    $d = metro_fixture();
    $shapes = [['LineID' => 'BL', 'Geometry' => 'LINESTRING(121.41 25.0, 121.42 25.0, 121.43 25.0, 121.44 25.0)']];
    $tt = [['StationID' => 'BL01', 'DestinationStationID' => 'BL04', 'ServiceDay' => ['Wednesday' => true],
        'Timetables' => [['DepartureTime' => '07:55'], ['DepartureTime' => '07:58'], ['DepartureTime' => '07:59']]]];
    $m = metro_build_model('TRTC', $d['stations'], $d['s2s'], $d['frequency'], $d['lines'], $shapes, $tt);
    eq(count(array_filter(metro_estimate_trains($m, null, wed_0800()), fn($t) => $t['k'] === 0)), 3);
    $board = trtc_parse_track([trow('永寧站', '海山站', '01:00', '2026-11-25 08:00:00')], wed_0800(), $m);
    $trains = array_values(array_filter(metro_estimate_trains($m, $board, wed_0800()), fn($t) => $t['k'] === 0));
    eq(array_map(fn($t) => [$t['i'], $t['j'], $t['source']], $trains), [[0, 1, 'live']], '北捷 API：只畫看板上的車');
    eq(trtc_check()['ok'], false, '沒設定帳號');
}
