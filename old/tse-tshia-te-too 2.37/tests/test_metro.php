<?php
// 捷運列車位置推估（和 Python 版同樣的測資、同樣的答案）
require_once LIB_DIR . '/metro.php';
require_once LIB_DIR . '/sheets.php';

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

function test_line_ids_fixed_by_stations()
{
    $sol = [['LineID' => 'A', 'Stations' => [['StationID' => 'A1'], ['StationID' => 'A2'], ['StationID' => 'A3']]]];
    $pats = [['line' => '', 'stations' => ['A1', 'A2', 'A3']], ['line' => 'A', 'stations' => ['A3', 'A1']], ['line' => 'X', 'stations' => ['Z1', 'Z2']]];
    eq(array_column(metro_normalize_lines($pats, $sol), 'line'), ['A', 'A', 'X'], '空白的 LineID 依車站改成 A；對不到車站的不動');
    $model = ['patterns' => [['line' => 'TYMC-A', 'stations' => ['A1', 'A2']]]];
    eq(count(metro_patterns_for_line($model, 'TYMC', 'A')), 1, '代碼寫法不同（前綴）也找得到');
    $model = ['patterns' => [['line' => 'Q', 'stations' => ['A1', 'A2']]]];
    eq(count(metro_patterns_for_line($model, 'TYMC', 'A')), 1, '整個系統只有一條線就全部算');
}

function test_model_summary()
{
    $m = ['has_timetable' => true, 'patterns' => [
        ['line' => 'V', 'stations' => [1, 2, 3], 'trips' => [2 => [1, 2, 3]]], ['line' => 'V', 'stations' => [3, 2, 1], 'trips' => [2 => [4]]],
        ['line' => 'V2', 'stations' => [7, 8], 'trips' => [2 => [5, 6]]], ['line' => 'V2', 'stations' => [8, 7], 'trips' => [2 => []]]]];
    eq(metro_model_summary($m), '2 條線（V 3 站、V2 2 站）、4 條路線（含方向）、平日 6 班車');
    eq(metro_model_summary(['has_timetable' => false, 'patterns' => [['line' => 'V'], ['line' => 'V']]]), '1 條線（V）、2 條路線（含方向）、沒有逐班時刻表，用班距');
}

function test_split_branches_tamsui_lrt()
{
    // 淡海輕軌的樣子：綠山線 V01–V11 往北，藍海線 V26–V28 在西邊，V28 靠近 V09；TDX 把它們排成一串
    $st = [];
    for ($i = 1; $i <= 11; $i++) {
        $st[sprintf('V%02d', $i)] = ['lat' => 25.155 + $i * 0.006, 'lon' => 121.46];
    }
    $st['V26'] = ['lat' => 25.192, 'lon' => 121.435];
    $st['V27'] = ['lat' => 25.200, 'lon' => 121.443];
    $st['V28'] = ['lat' => 25.2085, 'lon' => 121.452];
    $seq = array_merge(array_map(fn($i) => sprintf('V%02d', $i), range(1, 11)), ['V26', 'V27', 'V28']);
    $parts = metro_split_branches($seq, $st);
    eq(count($parts), 2, '分成綠山線、藍海線兩段，不硬連 V11→V26');
    eq($parts[0], array_slice($seq, 0, 11), '主線');
    // r12：藍海線的車從紅樹林開出，經共線段到濱海沙崙（V09）才轉往漁人碼頭——營運路徑要包含共線段
    eq($parts[1], array_merge(array_map(fn($i) => sprintf('V%02d', $i), range(1, 9)), ['V28', 'V27', 'V26']), '藍海線＝紅樹林…濱海沙崙＋台北海洋大學、沙崙、漁人碼頭');
    eq(metro_split_branches(['A', 'B', 'C'], []), [['A', 'B', 'C']], '沒有座標就照原本站序');
    $pats = metro_patterns_from_line_stations([['LineID' => 'V', 'Stations' => array_map(fn($id, $i) => ['StationID' => $id, 'Sequence' => $i], $seq, array_keys($seq))]], $st);
    eq(count($pats), 4, '兩段 × 兩個方向');
}

/** r12 驗收單 P0-05：TDX 把藍海線排成 V28、V27、V26 接在崁頂後面，而且崁頂到台北海洋大學不算遠（舊的「距離跳很遠」判斷抓不到） */
function test_split_branches_short_jump()
{
    $st = [];
    $lat = [25.1546, 25.1606, 25.1655, 25.1726, 25.1798, 25.1859, 25.1902, 25.1946, 25.1937, 25.1980, 25.2010];
    $lon = [121.4597, 121.4571, 121.4510, 121.4481, 121.4450, 121.4425, 121.4421, 121.4390, 121.4318, 121.4300, 121.4277];
    foreach ($lat as $i => $y) {
        $st[sprintf('V%02d', $i + 1)] = ['lat' => $y, 'lon' => $lon[$i]];
    }
    $st['V28'] = ['lat' => 25.1873, 'lon' => 121.4300];  // 台北海洋大學（離濱海沙崙近）
    $st['V27'] = ['lat' => 25.1858, 'lon' => 121.4247];  // 沙崙
    $st['V26'] = ['lat' => 25.1830, 'lon' => 121.4140];  // 淡水漁人碼頭
    $seq = array_merge(array_map(fn($i) => sprintf('V%02d', $i), range(1, 11)), ['V28', 'V27', 'V26']);
    $parts = metro_split_branches($seq, $st);
    eq(count($parts), 2, '不會變成「崁頂 → 台北海洋大學」的同一班車');
    eq(end($parts[0]), 'V11', '綠山線到崁頂');
    eq(array_slice($parts[1], -4), ['V09', 'V28', 'V27', 'V26'], '藍海線在濱海沙崙（V09）分岔');
    foreach ($parts as $p) {
        $pairs = array_map(fn($a, $b) => "$a>$b", array_slice($p, 0, -1), array_slice($p, 1));
        check(!in_array('V11>V28', $pairs, true), '任何一條路徑都沒有 V11 直接接 V28');
    }
    // 另一種排法：藍海線寫成 V26、V27、V28（遠端在前）也要接對端點
    $seq2 = array_merge(array_map(fn($i) => sprintf('V%02d', $i), range(1, 11)), ['V26', 'V27', 'V28']);
    eq(array_slice(metro_split_branches($seq2, $st)[1], -4), ['V09', 'V28', 'V27', 'V26'], '反過來排也接在 V09');
    // 已知相鄰站（站間行駛時間或營運路徑）優先：就算地理上離別站比較近，也接在真正的分岔站
    $hops = ['V08|V28' => true];
    eq(array_slice(metro_split_branches($seq, $st, $hops)[1], -4), ['V08', 'V28', 'V27', 'V26'], '有已知相鄰站就照資料');
}

/** r12：站間行駛時間只有一條路徑、營運路徑（StationOfRoute）有兩條：兩條都要進模型，分岔站以後各走各的 */
function test_station_of_route_adds_missing_branch()
{
    $stations = [];
    $pos = ['O01' => [24.990, 121.509], 'O02' => [25.010, 121.510], 'O12' => [25.063, 121.513], 'O13' => [25.063, 121.501], 'O21' => [25.022, 121.411],
        'O50' => [25.070, 121.497], 'O54' => [25.091, 121.464]];
    foreach ($pos as $id => $p) {
        $stations[] = ['StationID' => $id, 'StationName' => ['Zh_tw' => $id], 'StationPosition' => ['PositionLat' => $p[0], 'PositionLon' => $p[1]]];
    }
    $hops = fn($seq) => array_map(fn($a, $b, $i) => ['Sequence' => $i + 1, 'FromStationID' => $a, 'ToStationID' => $b, 'RunTime' => 120, 'StopTime' => 25],
        array_slice($seq, 0, -1), array_slice($seq, 1), array_keys(array_slice($seq, 1)));
    $s2s = [['LineID' => 'O', 'RouteID' => 'O-1', 'TravelTimes' => $hops(['O01', 'O02', 'O12', 'O13', 'O21'])]];
    $sor = [['LineID' => 'O', 'RouteID' => 'O-1', 'Direction' => 0, 'Stations' => array_map(fn($id, $i) => ['StationID' => $id, 'Sequence' => $i + 1], ['O01', 'O02', 'O12', 'O13', 'O21'], range(0, 4))],
        ['LineID' => 'O', 'RouteID' => 'O-2', 'Direction' => 0, 'Stations' => array_map(fn($id, $i) => ['StationID' => $id, 'Sequence' => $i + 1], ['O01', 'O02', 'O12', 'O50', 'O54'], range(0, 4))]];
    $model = metro_build_model('TRTC', $stations, $s2s, [], [['LineID' => 'O', 'LineName' => ['Zh_tw' => '中和新蘆線']]], [], [], [], $sor);
    $seqs = array_map(fn($p) => implode(',', $p['stations']), $model['patterns']);
    sort($seqs);
    eq($seqs, ['O01,O02,O12,O13,O21', 'O01,O02,O12,O50,O54', 'O21,O13,O12,O02,O01', 'O54,O50,O12,O02,O01'], '兩條營運路徑、兩個方向');
    $luzhou = array_values(array_filter($model['patterns'], fn($p) => end($p['stations']) === 'O54'))[0];
    eq($luzhou['route'], 'O-2', '保留路線代碼');
    eq($luzhou['stations'][3], 'O50', '大橋頭（O12）往蘆洲的下一站是三重國小（O50），不是台北橋');
    check(str_contains(implode('；', $model['warnings']), 'O-2'), '記下哪些路徑是用路線車站補的');
}

function test_metro_service_state()
{
    require_once LIB_DIR . '/sheets.php';
    $s = fn($hm) => (int) substr($hm, 0, 2) * 3600 + (int) substr($hm, 3, 2) * 60;
    eq(metro_service_state($s('02:31'), '06:00', '00:30', null, false), ['closed', 'first_last'], '凌晨 02:31：非營運');
    eq(metro_service_state($s('00:20'), '06:00', '00:30', null, false), ['running', 'first_last'], '末班過午夜：00:20 還在營運');
    eq(metro_service_state($s('05:59'), '06:00', '00:30', null, false), ['closed', 'first_last'], '首班前一分鐘');
    eq(metro_service_state($s('06:00'), '06:00', '00:30', null, false), ['running', 'first_last'], '首班那一分鐘');
    eq(metro_service_state($s('00:33'), '06:00', '00:30', null, false), ['closed', 'first_last'], '末班後超過 2 分鐘');
    eq(metro_service_state($s('10:00'), null, null, 600, true), ['running', 'assumed'], '沒有首末班、有估計班距');
    eq(metro_service_state($s('02:31'), null, null, null, true), ['closed', 'assumed'], '估計的營運時間外');
    eq(metro_service_state($s('02:31'), null, null, null, false), ['unknown', 'timetable'], '有時刻表但現在沒班：判斷不了，不說停駛');
}
