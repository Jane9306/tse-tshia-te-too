<?php
// 捷運列車位置推估（和 Python 版同樣的測資、同樣的答案）
require_once LIB_DIR . '/metro.php';

function make_model(string $op = 'KRTC', array $timetable = []): array
{
    $d = metro_fixture();
    $shapes = [['LineID' => 'BL', 'Geometry' => 'LINESTRING(121.41 25.0, 121.42 25.0, 121.43 25.0, 121.44 25.0)']];
    return metro_build_model($op, $d['stations'], $d['s2s'], $d['frequency'], $d['lines'], $shapes, $timetable);
}

function board_row(string $station, string $dest, $etaMin): array
{
    return ['StationID' => $station, 'DestinationStationID' => $dest, 'LineID' => 'BL', 'EstimateTime' => $etaMin,
        'SrcUpdateTime' => '2026-11-25T08:00:00+08:00'];
}

function test_model()
{
    $m = make_model();
    eq(count($m['patterns']), 2, '只給單一方向，自動補反方向');
    $f = $m['patterns'][0];
    eq($f['offsets'], [[0, 0], [120, 150], [250, 275], [365, 365]]);
    eq([$f['headsign'], $f['line_name'], $f['color']], ['站4', '板南線', '#E20B65']);
    // 存檔再讀回來（PHP serialize）還能用
    $back = unserialize(serialize($m));
    eq($back['snapper']->position([121.41, 25.0], [121.42, 25.0], 0.5)[0] > 121.414, true);
}

function test_schedule_only()
{
    $m = make_model();
    $trains = metro_estimate_trains($m, null, wed_0800());
    eq(count($trains), 6, '每個方向三班車');
    eq(array_unique(array_column($trains, 'source')), ['schedule']);
    $fwd = array_values(array_filter($trains, fn($t) => $t['k'] === 0));
    $spots = array_map(fn($t) => [$t['i'], $t['j'], round($t['frac'], 2)], $fwd);
    sort($spots);
    eq($spots, [[0, 0, 0.0], [1, 2, 0.3], [2, 3, 0.94]]);
}

function test_live_full_board()
{
    $m = make_model('KRTC');  // 高捷的看板列出每一站，只用看板推回來的車
    $board = metro_parse_board([board_row('BL03', 'BL04', 1), board_row('BL04', 'BL04', 3), board_row('BL02', 'BL04', 1),
        board_row('BL02', 'BL01', 2)], wed_0800());
    $trains = metro_estimate_trains($m, $board, wed_0800());
    eq(count($trains), 3);
    $spots = array_map(fn($t) => [$m['patterns'][$t['k']]['headsign'], $t['i'], $t['j'], round($t['frac'], 3), $t['source']], $trains);
    sort($spots);
    eq($spots, [['站1', 1, 1, 0.0, 'live'], ['站4', 0, 1, 0.5, 'live'], ['站4', 1, 2, 0.375, 'live']]);
}

function test_live_partial_board()
{
    $m = make_model('TRTC');  // 看板只列快進站的車：看板的車 + 班距補上其他車
    $board = metro_parse_board([board_row('BL03', 'BL04', 1), board_row('BL04', 'BL04', 3), board_row('BL02', 'BL04', 1),
        board_row('BL02', 'BL01', 2)], wed_0800());
    $sources = array_map(fn($t) => [$m['patterns'][$t['k']]['headsign'], $t['source']], metro_estimate_trains($m, $board, wed_0800()));
    sort($sources);
    eq($sources, [['站1', 'live'], ['站1', 'schedule'], ['站1', 'schedule'], ['站4', 'live'], ['站4', 'live'], ['站4', 'schedule']]);
}

function test_parse_board_and_headsign()
{
    $rows = metro_parse_board([
        ['StationID' => 'BL02', 'EstimateTime' => '3', 'TripHeadSign' => ['Zh_tw' => '往站4']],
        ['StationID' => 'BL02', 'EstimateTime' => null],
        ['StationID' => 'BL02', 'EstimateTime' => 2, 'SrcUpdateTime' => '2026-11-25T07:30:00+08:00'],  // 太舊
    ], wed_0800());
    eq(count($rows), 2);
    eq([$rows[0]['eta'], $rows[0]['headsign'], $rows[0]['at']], [180.0, '往站4', 28800.0]);
    eq($rows[1]['at'], 28800.0, '舊時間戳不採用');
    $m = make_model();
    $row = metro_parse_board([['StationID' => 'BL02', 'EstimateTime' => 1, 'TripHeadSign' => '往站1']], wed_0800())[0];
    eq($m['patterns'][metro_pick_pattern($m['patterns'], $row)]['headsign'], '站1');
}

function test_after_midnight_uses_yesterday()
{
    $p = make_model()['patterns'][0];
    $p['bands'] = [4 => [[9 * 3600, 24 * 3600 + 1800, 360]]];  // 星期五 09:00–00:30
    eq(metro_scheduled_departures($p, 120, 5), [[0.0, 360]], '星期五 24:00 的車星期六 00:02 還在路上');
}

function entry(string $station, string $dest, array $times, array $days = ['Wednesday']): array
{
    return ['StationID' => $station, 'DestinationStationID' => $dest, 'ServiceDay' => array_fill_keys($days, true),
        'Timetables' => array_map(fn($t) => ['DepartureTime' => $t], $times)];
}

function test_timetable_trips_and_positions()
{
    $tt = [entry('BL01', 'BL04', ['07:55', '07:58']), entry('BL02', 'BL04', ['07:57', '08:00', '07:59']),
        entry('BL03', 'BL04', ['07:59', '08:02']), entry('BL01', 'BL03', ['07:59']), entry('BL01', 'BL04', ['08:30'], ['Sunday'])];
    $m = make_model('KRTC', $tt);
    $trips = $m['patterns'][0]['trips'][2];
    sort($trips);
    eq($trips, [[0, 28500, 3], [0, 28680, 3], [0, 28740, 2], [1, 28740, 3]], '星期三的每一班車');
    eq($m['patterns'][0]['trips'][6], [[0, 30600, 3]], '星期天只有 08:30');
    $fwd = array_values(array_filter(metro_estimate_trains($m, null, wed_0800()), fn($t) => $t['k'] === 0));
    eq(array_unique(array_column($fwd, 'source')), ['timetable']);
    $spots = array_map(fn($t) => [$t['i'], $t['j']], $fwd);
    sort($spots);
    eq($spots, [[0, 1], [1, 1], [1, 2], [2, 3]]);
    $later = array_values(array_filter(metro_estimate_trains($m, null, wed_0800()->modify('+4 minutes')), fn($t) => $t['k'] === 0));
    eq(array_map(fn($t) => [$t['i'], $t['j']], $later), [[2, 3]], '區間車過了終點就消失');
}

function test_features_and_api()
{
    $d = metro_fixture();
    fake_http(['v2/Rail/Metro/Station/KRTC' => $d['stations'], 'v2/Rail/Metro/S2STravelTime/KRTC' => $d['s2s'],
        'v2/Rail/Metro/Frequency/KRTC' => $d['frequency'], 'v2/Rail/Metro/Line/KRTC' => $d['lines']]);
    $GLOBALS['METRO_BUILD_INLINE'] = true;
    $fc = metro_positions(['KRTC']);
    eq($fc['systems']['KRTC']['board'], false);
    eq(count($fc['features']), 6);
    $p = $fc['features'][0]['properties'];
    eq([$p['operator_name'], $p['source']], ['高雄捷運', 'schedule']);
    foreach ($fc['features'] as $f) {
        $b = $f['properties']['bearing'];
        check($b === null || ($b >= 0 && $b < 360), '方位角');
        check($f['properties']['speed'] >= 0, '時速');
    }
}

function test_model_loading_spawns_background()
{
    fake_http([]);
    unset($GLOBALS['METRO_BUILD_INLINE']);
    try {
        metro_model('TMRT');
        throw new Exception('應該要丟出 Loading');
    } catch (Loading $e) {
        check(str_contains($e->getMessage(), '臺中捷運'), $e->getMessage());
    }
    check(is_file(DATA_DIR . '/state/metro-build-TMRT'), '有記下背景下載');
}
