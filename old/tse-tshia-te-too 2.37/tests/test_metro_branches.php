<?php
// r11.2：有分岔的捷運線（中和新蘆線：南勢角－大橋頭共用，之後分成迴龍、蘆洲）
require_once LIB_DIR . '/boards.php';

/** 假的分岔線：O01 南勢角、O02 頂溪、O03 大橋頭（分岔點），O04 新莊、O05 迴龍；O50 三重國小、O51 蘆洲 */
function forked_fixture(): array
{
    $names = ['O01' => '南勢角', 'O02' => '頂溪', 'O03' => '大橋頭', 'O04' => '新莊', 'O05' => '迴龍', 'O50' => '三重國小', 'O51' => '蘆洲'];
    $pos = ['O01' => [121.51, 24.99], 'O02' => [121.51, 25.01], 'O03' => [121.51, 25.06], 'O04' => [121.45, 25.04], 'O05' => [121.41, 25.02],
        'O50' => [121.49, 25.07], 'O51' => [121.46, 25.09]];
    $stations = [];
    foreach ($names as $id => $n) {
        $stations[] = ['StationID' => $id, 'StationName' => ['Zh_tw' => $n], 'StationPosition' => ['PositionLon' => $pos[$id][0], 'PositionLat' => $pos[$id][1]]];
    }
    $hops = function (array $seq) {
        $out = [];
        for ($i = 0; $i < count($seq) - 1; $i++) {
            $out[] = ['Sequence' => $i + 1, 'FromStationID' => $seq[$i], 'ToStationID' => $seq[$i + 1], 'RunTime' => 120, 'StopTime' => 25];
        }
        return $out;
    };
    $freq = [];
    foreach (['O-1', 'O-2'] as $rid) {
        $freq[] = ['LineID' => 'O', 'RouteID' => $rid, 'ServiceDay' => array_fill_keys(WEEKDAYS, 1),
            'Headways' => [['StartTime' => '06:00', 'EndTime' => '24:00', 'MinHeadwayMins' => 6, 'MaxHeadwayMins' => 8]]];
    }
    return ['stations' => $stations, 'lines' => [['LineID' => 'O', 'LineName' => ['Zh_tw' => '中和新蘆線']]],
        's2s' => [['LineID' => 'O', 'RouteID' => 'O-1', 'TravelTimes' => $hops(['O01', 'O02', 'O03', 'O04', 'O05'])],
            ['LineID' => 'O', 'RouteID' => 'O-2', 'TravelTimes' => $hops(['O01', 'O02', 'O03', 'O50', 'O51'])]],
        'frequency' => $freq];
}

function test_forked_line_has_two_branches()
{
    reset_state();
    $d = forked_fixture();
    fake_http(['v2/Rail/Metro/Station/KRTC' => $d['stations'], 'v2/Rail/Metro/S2STravelTime/KRTC' => $d['s2s'],
        'v2/Rail/Metro/Frequency/KRTC' => $d['frequency'], 'v2/Rail/Metro/Line/KRTC' => $d['lines']]);
    $GLOBALS['METRO_BUILD_INLINE'] = true;
    $s = metro_line_sheet('KRTC', 'O');
    eq(array_column($s['branches'], 'label'), ['南勢角－迴龍', '南勢角－蘆洲'], '兩個支線，共用的南勢角寫前面');
    $heads = array_map(fn($b) => array_column($b['directions'], 'headsign'), $s['branches']);
    eq($heads, [['迴龍', '南勢角'], ['蘆洲', '南勢角']]);
    eq(array_column($s['branches'][1]['directions'][0]['stations'], 'name'), ['南勢角', '頂溪', '大橋頭', '三重國小', '蘆洲'], '蘆洲支線的站都在');
    eq($s['directions'], $s['branches'][0]['directions'], '舊的 directions 還在（第一個支線），舊前端照樣能用');

    // 往迴龍、往蘆洲：只畫開往自己支線的車
    foreach ([0 => '迴龍', 1 => '蘆洲'] as $b => $end) {
        $hs = array_unique(array_column($s['branches'][$b]['directions'][0]['trains'], 'headsign'));
        eq(array_values($hs), [$end], "往{$end}的方向只有往{$end}的車");
    }
    // 往南勢角：大橋頭以南是共用段，兩個支線開過來的車都停，所以兩邊看到的「大橋頭下一班」一樣（取比較早的）
    $eta = fn($b) => array_column($s['branches'][$b]['directions'][1]['stations'], 'eta', 'name')['大橋頭'];
    check($eta(0) !== null, '大橋頭往南勢角有下一班');
    eq($eta(0), $eta(1), '共用段的下一班：迴龍來的、蘆洲來的都算');
    // 往迴龍的方向，共用段的下一班不能算到往蘆洲的車：兩個支線各自的時間
    $toEnd = fn($b) => array_column($s['branches'][$b]['directions'][0]['stations'], 'eta', 'name')['頂溪'];
    check($toEnd(0) !== null && $toEnd(1) !== null, '頂溪往迴龍、往蘆洲都有下一班');
}

function test_branches_helper_skips_short_turns()
{
    $p = fn($seq) => ['stations' => $seq, 'names' => $seq, 'coords' => array_fill(0, count($seq), [0, 0])];
    $reps = metro_line_branches([$p(['A', 'B', 'C', 'D']), $p(['D', 'C', 'B', 'A']), $p(['B', 'C']), $p(['C', 'X'])]);
    eq(count($reps), 2, '區間車（B－C）包含在主線裡，不另外算；C－X 是支線');
    eq($reps[1]['p']['stations'], ['C', 'X'], '跟主線共用的 C 寫前面');
}

function test_single_line_has_no_branches()
{
    reset_state();
    $d = metro_fixture();
    fake_http(['v2/Rail/Metro/Station/KRTC' => $d['stations'], 'v2/Rail/Metro/S2STravelTime/KRTC' => $d['s2s'],
        'v2/Rail/Metro/Frequency/KRTC' => $d['frequency'], 'v2/Rail/Metro/Line/KRTC' => $d['lines']]);
    $GLOBALS['METRO_BUILD_INLINE'] = true;
    eq(isset(metro_line_sheet('KRTC', 'BL')['branches']), false, '沒有分岔的線不多一排按鈕');
}
