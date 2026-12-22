<?php
// 公車路線在別的縣市（TDX 依主管縣市分）：路線動態、導航的即時到站都要找得到
require_once LIB_DIR . '/sheets.php';

function test_bus_sheet_other_city()
{
    // 新店客運 906 跑在臺北市（忠孝敦化路口），TDX 卻放在新北市：從行程點「路線動態」要找得到，不是「找不到站牌」
    reset_state();
    $p = fn($lon, $lat) => ['PositionLon' => $lon, 'PositionLat' => $lat];
    $stops906 = [['RouteUID' => 'NWT10906', 'RouteName' => ['Zh_tw' => '906'], 'Direction' => 0, 'Stops' => [
        ['StopUID' => 'NWT1', 'StopSequence' => 1, 'StopName' => ['Zh_tw' => '忠孝敦化路口'], 'StopPosition' => $p(121.5490, 25.0415)],
        ['StopUID' => 'NWT2', 'StopSequence' => 2, 'StopName' => ['Zh_tw' => '基隆長興街口'], 'StopPosition' => $p(121.5440, 25.0160)]]]];
    $routes = sample_tdx() + [
        'v2/Bus/StopOfRoute/City/Taipei/906' => [],
        'v2/Bus/StopOfRoute/City/NewTaipei/906' => $stops906,
        'v2/Bus/StopOfRoute/City/Taipei/907' => [],
        'v2/Bus/StopOfRoute/City/NewTaipei/907' => [['RouteUID' => 'NWT10907', 'RouteName' => ['Zh_tw' => '907'], 'Direction' => 0, 'Stops' => [
            ['StopUID' => 'NWT3', 'StopSequence' => 1, 'StopName' => ['Zh_tw' => '板橋'], 'StopPosition' => $p(121.46, 25.01)]]]],
    ];
    fake_http($routes);
    run_seed([]);
    db()->exec("INSERT OR REPLACE INTO bus_route (route_id, city, name_zh, search, operator_id) VALUES ('NWT10906', 'NewTaipei', '906', '906', '300')");
    $s = bus_sheet('Taipei', '', '906', '忠孝敦化路口');
    eq([$s['city'], $s['route_id'], $s['directions'][0]['stops'][0]['name']], ['NewTaipei', 'NWT10906', '忠孝敦化路口'], '資料庫查到是新北市的路線');
    $t = bus_sheet('Taipei', '', '907');
    eq([$t['city'], $t['route_id']], ['NewTaipei', 'NWT10907'], '資料庫沒有：附近的縣市依序試');
    eq(bus_sheet_candidates('Taipei', 'NWT10906', '906'), [['NewTaipei', 'NWT10906']], '有路線代碼：看代碼開頭');
    eq(bus_sheet_candidates('Taipei', 'THB1815', '1815'), [['InterCity', 'THB1815']], '公路客運');
    // 臺北市的資料裡有名字很像、但不完全一樣的路線（假資料會回傳全部）：還是要找到新北市名稱完全一樣的
    eq(bus_sheet('Taipei', '', '907')['route_id'], 'NWT10907');
}

function test_shuangbei_line_search()
{
    // 雙北：查路線選「雙北」（臺北市）也找得到新北市的公車
    require_once LIB_DIR . '/linesearch.php';
    reset_state();
    fake_http(sample_tdx());
    run_seed([]);
    db()->exec("INSERT OR REPLACE INTO bus_route (route_id, city, name_zh, search, operator_id, departure, destination) VALUES ('NWT10906', 'NewTaipei', '906', '906', '300', '錦繡', '捷運忠孝敦化站')");
    db()->exec("INSERT OR REPLACE INTO bus_route (route_id, city, name_zh, search, operator_id) VALUES ('TXG906', 'Taichung', '906', '906', '400')");
    eq(city_group('NewTaipei'), ['Taipei', 'NewTaipei']);
    eq(city_group('Taichung'), ['Taichung']);
    eq(array_column(line_search('906', 'Taipei', 12, 'Taipei')['bus'], 'route_id'), ['NWT10906'], '縣市選雙北：新北市的 906 找得到、臺中的不會出現');
    eq(array_column(line_search('906', 'Taipei', 12, null)['bus'], 'route_id')[0], 'NWT10906', '全部縣市：雙北的排前面');
}
