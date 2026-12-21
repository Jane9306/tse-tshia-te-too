<?php
// 查路線：公車路線名稱、捷運線名與顏色、臺鐵車次
require_once LIB_DIR . '/linesearch.php';

function test_line_search_bus_and_metro()
{
    reset_state();
    fake_http(sample_tdx());
    run_seed([]);
    $r = line_search('307', 'Taipei');
    eq([count($r['bus']), $r['bus'][0]['route'], $r['bus'][0]['from'], $r['bus'][0]['to'], $r['metro']], [1, '307', '莒光', '板橋前站', []]);
    eq(line_search('307路公車')['bus'][0]['route'], '307', '「路」「公車」拿掉再找');
    eq(line_search('0東')['bus'][0]['operator'], '首都客運');
    eq(array_column(line_search('板南線')['metro'], 'line'), ['BL']);
    eq(array_column(line_search('捷運藍線')['metro'], 'line'), ['BL'], '顏色的叫法');
    eq(array_column(line_search('BL')['metro'], 'line'), ['BL'], '路線代碼');
    eq(count(line_search('', 'Taipei')['metro']) > 0, true, '沒輸入：列出這個縣市的捷運');
    eq(line_search('高鐵 307')['bus'], [], '有「高鐵」就不找公車');
    eq(count(line_search('307', 'Taipei', 12, 'Taipei')['bus']), 1, '選臺北市');
    eq(line_search('307', 'Taipei', 12, 'Taichung')['bus'], [], '選臺中市就沒有臺北的 307');
}

function test_line_search_train()
{
    reset_state();
    fake_http(tra_fixture());
    $r = line_search('152');
    $nos = array_column($r['train'], 'no');
    eq(in_array('152', $nos, true) || $nos === [], true);
    $model = rail_model('tra');
    $t = $model['trains'][0];
    $hit = line_search($t['no'] . ' 次')['train'];
    eq([count($hit) >= 1, $hit[0]['no'], $hit[0]['system'], $hit[0]['from']], [true, $t['no'], 'tra', $t['from']]);
}

function test_line_search_thsr_leading_zero()
{
    // 驗收單 P1：「高鐵0123」查不到。車次有前導 0，也可能今天沒開、或時刻表讀不到——都要有結果或說明
    reset_state();
    $p = fn($lon, $lat) => ['PositionLon' => $lon, 'PositionLat' => $lat];
    $st = fn($id, $name, $t) => ['StopSequence' => 0, 'StationID' => $id, 'StationName' => ['Zh_tw' => $name], 'ArrivalTime' => $t, 'DepartureTime' => $t];
    $train = function ($no, $a, $b) use ($st) {
        $x = [$st('1000', '台北', $a), $st('1070', '左營', $b)];
        $x[1]['StopSequence'] = 1;
        return ['DailyTrainInfo' => ['TrainNo' => $no, 'TrainTypeName' => ['Zh_tw' => '高鐵']], 'StopTimes' => $x];
    };
    fake_http(['v2/Rail/THSR/Station' => [['StationID' => '1000', 'StationName' => ['Zh_tw' => '台北'], 'StationPosition' => $p(121.517, 25.047)],
        ['StationID' => '1070', 'StationName' => ['Zh_tw' => '左營'], 'StationPosition' => $p(120.307, 22.687)]],
        'v2/Rail/THSR/DailyTimetable/Today' => [$train('0123', '08:46', '10:21')], 'v2/Rail/THSR/Shape' => []]);
    foreach (['高鐵0123', '高鐵 0123', '高鐵123', '高鐵 123 次', '0123'] as $q) {
        $hit = line_search($q)['train'];
        eq([count($hit), $hit[0]['no'] ?? null, $hit[0]['system'] ?? null], [1, '0123', 'thsr'], "「{$q}」找得到高鐵 0123 次");
    }
    $miss = line_search('高鐵 0999');
    eq($miss['train'], []);
    check(str_contains(implode('', $miss['notes']), '今天') && str_contains(implode('', $miss['notes']), '0999'), '今天沒開：說清楚（' . implode('', $miss['notes']) . '）');
    reset_state();
    fake_http(['v2/Rail/THSR/Station' => ['__status' => 500, 'body' => 'down'], 'v2/Rail/THSR/DailyTimetable/Today' => ['__status' => 500, 'body' => 'down']]);
    $err = line_search('高鐵0123');
    check(str_contains(implode('', $err['notes']), '高鐵時刻表暫時讀不到'), '讀不到：說出來，不是空白（' . implode('', $err['notes']) . '）');
}

function test_line_search_short_number_finds_exact_route()
{
    // 驗收回饋：查「1」找不到 1 路。含有「1」的路線有幾千條，原本先任意取 200 條再排序，1 路可能沒被取到
    reset_state();
    fake_http(sample_tdx());
    run_seed([]);
    $rows = [];
    for ($i = 0; $i < 260; $i++) {  // 先放 260 條含有 1 的新北路線（資料庫的自然順序排在前面）
        $rows[] = ['route_id' => sprintf('NWT9%04d', $i), 'city' => 'NewTaipei', 'name_zh' => (100 + $i) . '1', 'search' => (100 + $i) . '1',
            'departure' => 'A', 'destination' => 'B', 'operator_id' => 'x'];
    }
    $rows[] = ['route_id' => 'KEE0001', 'city' => 'Keelung', 'name_zh' => '1', 'search' => '1', 'departure' => '基隆', 'destination' => '八斗子', 'operator_id' => 'x'];
    $rows[] = ['route_id' => 'TPE0001', 'city' => 'Taipei', 'name_zh' => '1', 'search' => '1', 'departure' => '萬華', 'destination' => '臺北車站', 'operator_id' => 'x'];
    db_save(db(), 'bus_route', ['route_id', 'city', 'name_zh', 'search', 'departure', 'destination', 'operator_id'], $rows);
    $r = line_search('1', 'Taipei');
    eq(array_slice(array_column($r['bus'], 'route_id'), 0, 2), ['TPE0001', 'KEE0001'], '1 路排第一個，地圖所在縣市（雙北）的先');
    $r2 = line_search('1', 'Taipei', 12, 'Taipei');
    eq($r2['bus'][0]['route_id'], 'TPE0001', '選了雙北也找得到');
}
