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
