<?php
// r12 驗收單 P0-02、P0-03、P0-04：轉乘接不接得上、指定出發、指定抵達（用假的 TDX 回應重播，不花點數）
require_once LIB_DIR . '/maas.php';

/** 假的 TDX 路段 */
function sec(string $type, array $transport, array $a, array $b, ?int $len = null): array
{
    $s = ['type' => $type, 'transport' => $transport, 'departure' => $a, 'arrival' => $b];
    if ($len !== null) {
        $s['travelSummary'] = ['length' => $len];
    }
    return $s;
}
function at(string $name, float $lat, float $lon, string $time): array
{
    return ['time' => $time, 'place' => ['name' => $name, 'location' => ['lat' => $lat, 'lng' => $lon]]];
}

const LUZHOU = [25.0915, 121.4645];
const SANHE = [25.0767, 121.4864];
const CAILIAO = [25.0603, 121.4917];
const HUILONG = [25.0219, 121.4113];
const DAQIAOTOU = [25.0633, 121.5130];

/** 蘆洲 → 迴龍：TDX 給的是「三和國中下車，接一段沒有路線名的連接，菜寮上車」（兩站相距約 1.9 公里） */
function cross_branch_route(string $day, string $metro2Dep): array
{
    $t = fn($hm) => "{$day}T$hm:00";
    $o = LUZHOU;
    return ['sections' => [
        sec('pedestrian', [], at('', $o[0] + 0.0002, $o[1], $t('07:55')), at('蘆洲站 出口1', $o[0], $o[1], $t('07:56')), 30),
        sec('transit', ['mode' => 'Transit'], at('蘆洲站 出口1', $o[0], $o[1], $t('07:56')), at('蘆洲', $o[0], $o[1], $t('07:57'))),
        sec('transit', ['mode' => 'Subway', 'name' => '中和新蘆線', 'shortName' => '中和新蘆線', 'headsign' => '南勢角'],
            at('蘆洲', $o[0], $o[1], $t('07:58')), at('三和國中', SANHE[0], SANHE[1], $t('08:03'))),
        sec('transit', ['mode' => 'Transit'], at('三和國中', SANHE[0], SANHE[1], $t('08:03')), at('三和國中站 出口1', SANHE[0], SANHE[1], $t('08:04'))),
        sec('transit', ['mode' => 'Transit'], at('三和國中站 出口1', SANHE[0], SANHE[1], $t('08:04')), at('菜寮站 出口3', CAILIAO[0], CAILIAO[1], $t('08:05'))),
        sec('transit', ['mode' => 'Transit'], at('菜寮站 出口3', CAILIAO[0], CAILIAO[1], $t('08:05')), at('菜寮', CAILIAO[0], CAILIAO[1], $t('08:06'))),
        sec('transit', ['mode' => 'Subway', 'name' => '中和新蘆線', 'shortName' => '中和新蘆線', 'headsign' => '迴龍'],
            at('菜寮', CAILIAO[0], CAILIAO[1], $t($metro2Dep)), at('迴龍', HUILONG[0], HUILONG[1], $t('08:55'))),
        sec('pedestrian', [], at('迴龍', HUILONG[0], HUILONG[1], $t('08:55')), at('', HUILONG[0] + 0.0008, HUILONG[1], $t('08:57')), 90),
    ]];
}

function test_cross_station_transfer_too_short_is_removed()
{
    reset_state();
    $GLOBALS['MAAS_REJECTED'] = [];
    $js = maas_parse_response(['data' => ['routes' => [cross_branch_route('2026-12-22', '08:06')]]]);
    eq(count($js), 0, '三和國中到菜寮約 1.9 公里、只有 3 分：趕不上，不列為方案');
    $why = $GLOBALS['MAAS_REJECTED'][0] ?? '';
    check(str_contains($why, '三和國中') && str_contains($why, '菜寮') && str_contains($why, '出站'), "說清楚原因：$why");
}

function test_cross_station_transfer_with_time_becomes_walk()
{
    reset_state();
    $js = maas_parse_response(['data' => ['routes' => [cross_branch_route('2026-12-22', '08:46')]]]);
    eq(count($js), 1, '中間有 43 分：走得到，留下');
    $j = $js[0];
    $walks = array_values(array_filter($j['legs'], fn($l) => !empty($l['out_of_station'])));
    check(count($walks) >= 1, '中間那段改成「出站走路」');
    $gap = distance_m(SANHE[0], SANHE[1], CAILIAO[0], CAILIAO[1]);
    check($j['walk_m'] >= $gap * 1.25 - 1, "共走距離含跨站那段（{$j['walk_m']} 公尺 ≥ 直線 " . round($gap) . ' × 1.25）');
    $metro = array_values(array_filter($j['legs'], fn($l) => $l['mode'] === 'metro'));
    eq([!empty($metro[0]['exit_after']), !empty($metro[1]['enter_before'])], [true, true], '前一段出站、後一段重新進站：票價分開算');
    $need = array_sum(array_map(fn($l) => !empty($l['out_of_station']) ? $l['duration'] : 0, $j['legs']));
    check($need >= $gap * 1.25 / WALK_SPEED_MPS, '走路時間改成走得到的時間（前端的轉乘緩衝才對）');
}

function test_same_station_transfer_untouched()
{
    reset_state();
    $t = fn($hm) => "2026-12-22T$hm:00";
    $d = DAQIAOTOU;
    $route = ['sections' => [
        sec('transit', ['mode' => 'Subway', 'name' => '中和新蘆線', 'shortName' => '中和新蘆線', 'headsign' => '南勢角'],
            at('蘆洲', LUZHOU[0], LUZHOU[1], $t('07:58')), at('大橋頭', $d[0], $d[1], $t('08:10'))),
        sec('transit', ['mode' => 'Transit'], at('大橋頭', $d[0], $d[1], $t('08:10')), at('大橋頭', $d[0] + 0.0003, $d[1], $t('08:12'))),
        sec('transit', ['mode' => 'Subway', 'name' => '中和新蘆線', 'shortName' => '中和新蘆線', 'headsign' => '迴龍'],
            at('大橋頭', $d[0] + 0.0003, $d[1], $t('08:13')), at('迴龍', HUILONG[0], HUILONG[1], $t('08:40'))),
    ]];
    $js = maas_parse_response(['data' => ['routes' => [$route]]]);
    eq(count($js), 1);
    eq(array_filter(array_column($js[0]['legs'], 'out_of_station')), [], '大橋頭同站換車：站內轉乘，不改');
}

function test_gap_without_connector_gets_walk()
{
    reset_state();
    $t = fn($hm) => "2026-12-22T$hm:00";
    $route = ['sections' => [
        sec('transit', ['mode' => 'Bus', 'name' => '307', 'shortName' => '307', 'headsign' => '板橋'], at('公館', 25.0146, 121.5341, $t('08:10')), at('西門', 25.0421, 121.5081, $t('08:30'))),
        // 下一段從 600 公尺外開始，中間沒有任何走路段
        sec('transit', ['mode' => 'Bus', 'name' => '綠1', 'shortName' => '綠1', 'headsign' => 'X'], at('北門', 25.0478, 121.5110, $t('08:45')), at('某站', 25.06, 121.52, $t('09:00'))),
    ]];
    $js = maas_parse_response(['data' => ['routes' => [$route]]]);
    eq(count($js), 1, '中間有 15 分：補一段走路後留下');
    $inferred = array_values(array_filter($js[0]['legs'], fn($l) => !empty($l['inferred'])));
    eq(count($inferred), 1, '補上一段走路');
    check($js[0]['walk_m'] >= 600, '共走距離含補上的那段');
}

function test_time_window_boundaries()
{
    $j = fn($dep, $arr) => ['depart' => $dep, 'arrive' => $arr];
    $w = new DateTimeImmutable('2026-12-22T08:00:00+08:00');
    eq(maas_in_window($j('2026-12-22T08:00:00+08:00', '2026-12-22T08:30:00+08:00'), $w, false), true, '剛好 08:00 出門：算');
    eq(maas_in_window($j('2026-12-22T07:59:59+08:00', '2026-12-22T08:30:00+08:00'), $w, false), false, '早 1 秒：不算');
    eq(maas_in_window($j('2026-12-22T08:00:01+08:00', '2026-12-22T08:30:00+08:00'), $w, false), true, '晚 1 秒：算');
    eq(maas_in_window($j('2026-12-22T07:30:00+08:00', '2026-12-22T08:00:00+08:00'), $w, true), true, '剛好 08:00 到：算');
    eq(maas_in_window($j('2026-12-22T07:30:00+08:00', '2026-12-22T08:00:01+08:00'), $w, true), false, '晚 1 秒到：不算');
    $late = new DateTimeImmutable('2026-12-22T23:50:00+08:00');
    eq(maas_in_window($j('2026-12-23T00:10:00+08:00', '2026-12-23T00:40:00+08:00'), $late, false), true, '跨午夜：隔天 00:10 出門算在 23:50 之後');
    eq(maas_in_window($j('2026-12-22T23:40:00+08:00', '2026-12-23T00:20:00+08:00'), $late, false), false, '23:40 出門：早於 23:50');
    eq(maas_in_window($j('2026-12-22T23:00:00+08:00', '2026-12-23T00:10:00+08:00'), new DateTimeImmutable('2026-12-23T00:00:00+08:00'), true), false, '指定 00:00 前到、00:10 才到：不算');
}

/** 假的 TDX：照查詢時間給方案。出發模式：第一班車在查詢時間後 1 分開，但「出門」（走路開始）提早 4 分（驗收單 P0-03 的情況） */
function fake_depart_planner(): callable
{
    return function (string $url) {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $t = new DateTimeImmutable($q['depart'] . '+08:00');
        $f = fn($x) => $x->format('Y-m-d\TH:i:s');
        $routes = [];
        foreach ([0, 6, 12] as $k) {
            $ride = $t->modify('+' . (1 + $k) . ' minutes');
            $routes[] = ['sections' => [
                sec('pedestrian', [], at('', 25.0145, 121.5343, $f($ride->modify('-5 minutes'))), at('公館', 25.0146, 121.5341, $f($ride)), 300),
                sec('transit', ['mode' => 'Subway', 'name' => '松山新店線', 'shortName' => '松山新店線', 'headsign' => '松山'],
                    at('公館', 25.0146, 121.5341, $f($ride)), at('台北車站', 25.0461, 121.5170, $f($ride->modify('+14 minutes')))),
            ]];
        }
        return ['data' => ['routes' => $routes]];
    };
}

function test_depart_at_excludes_earlier_leaving()
{
    reset_state();
    putenv('FAKE_NOW=2026-12-21T23:00:00+08:00');
    fake_http(sample_tdx() + ['api/maas/routing' => fake_depart_planner()]);
    $when = new DateTimeImmutable('2026-12-22T08:00:00+08:00');
    $res = maas_plan([25.0145, 121.5343], [25.0478, 121.5170], $when, false, 5, []);
    putenv('FAKE_NOW=2026-11-25T08:00:00+08:00');
    foreach ($res['journeys'] as $j) {
        check(maas_time($j['depart']) >= $when, "主要方案都在 08:00 以後出門（{$j['depart']}）");
    }
    check(count($res['journeys']) >= 3, '還是有 3 個以上可以選');
    eq(array_map(fn($j) => substr($j['depart'], 11, 5), $res['early']), ['07:56'], '07:56 出門的另外放在「要提早出門」');
}

/** 假的 TDX：抵達模式。TDX 的抵達時間只算到列車進站，出站走到目的地還要 2 分（驗收單 P0-04 的情況）；
 *  另外給一個「06:04 出門、在西門等 92 分」的方案，和「07:34 出門」同時到、同票價、同轉乘 */
function fake_arrive_planner(): callable
{
    return function (string $url) {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $t = new DateTimeImmutable($q['arrival'] . '+08:00');
        $f = fn($x) => $x->format('Y-m-d\TH:i:s');
        $mk = function (DateTimeImmutable $leave, DateTimeImmutable $ride1, DateTimeImmutable $ride2) use ($t, $f) {
            return ['sections' => [
                sec('pedestrian', [], at('', 25.0145, 121.5343, $f($leave)), at('公館', 25.0146, 121.5341, $f($ride1)), 100),
                sec('transit', ['mode' => 'Subway', 'name' => '松山新店線', 'shortName' => '松山新店線', 'headsign' => '松山'],
                    at('公館', 25.0146, 121.5341, $f($ride1)), at('西門', 25.0421, 121.5081, $f($ride1->modify('+10 minutes')))),
                sec('transit', ['mode' => 'Subway', 'name' => '板南線', 'shortName' => '板南線', 'headsign' => '南港展覽館'],
                    at('西門', 25.0421, 121.5081, $f($ride2)), at('市政府', 25.0411, 121.5650, $f($t))),
                sec('pedestrian', [], at('市政府', 25.0411, 121.5650, $f($t)), at('', 25.0405, 121.5660, $f($t->modify('+2 minutes'))), 120),
            ]];
        };
        $ride2 = $t->modify('-13 minutes');
        return ['data' => ['routes' => [
            $mk($t->modify('-26 minutes'), $t->modify('-25 minutes'), $ride2),
            $mk($t->modify('-116 minutes'), $t->modify('-115 minutes'), $ride2),  // 很早出門、在西門等 90 多分
        ]]];
    };
}

function test_arrive_by_counts_final_walk_and_drops_long_waits()
{
    reset_state();
    putenv('FAKE_NOW=2026-12-21T23:00:00+08:00');
    $calls = fake_http(sample_tdx() + ['api/maas/routing' => fake_arrive_planner()]);
    $when = new DateTimeImmutable('2026-12-22T08:00:00+08:00');
    $res = maas_plan([25.0145, 121.5343], [25.0405, 121.5660], $when, true, 5, []);
    putenv('FAKE_NOW=2026-11-25T08:00:00+08:00');
    check(count($res['journeys']) >= 1, '有能準時到的方案');
    foreach ($res['journeys'] as $j) {
        check(maas_time($j['arrive']) <= $when, "最終抵達（含出站、走路）不晚於 08:00（{$j['arrive']}）");
    }
    check(count($res['late']) >= 1 && substr($res['late'][0]['arrive'], 11, 5) === '08:02', '08:02 才到的放在「會晚到」');
    $byArrive = [];
    foreach ($res['journeys'] as $j) {
        $byArrive[$j['arrive']][] = substr($j['depart'], 11, 5);
    }
    foreach ($byArrive as $deps) {
        eq(count($deps), 1, '同一時間到的：只留最晚出門的那個（' . implode('、', $deps) . '）');
    }
    check(str_contains(implode('；', $res['warnings']), '要等很久轉車'), '說明省略了等很久的方案');
    $n = count(array_filter((array) $calls, fn($u) => str_contains($u, 'maas/routing')));
    check($n <= MAAS_QUERIES_FEW, "查 TDX 次數有上限（$n 次）");
}

function test_arrive_by_nothing_fits_says_so()
{
    reset_state();
    putenv('FAKE_NOW=2026-12-21T23:00:00+08:00');
    // TDX 不管怎麼查都只給 08:02 到的
    fake_http(sample_tdx() + ['api/maas/routing' => function () {
        $f = fn($hm) => "2026-12-22T$hm:00";
        return ['data' => ['routes' => [['sections' => [
            sec('transit', ['mode' => 'Subway', 'name' => '板南線', 'shortName' => '板南線', 'headsign' => '南港展覽館'], at('西門', 25.0421, 121.5081, $f('07:40')), at('市政府', 25.0411, 121.5650, $f('08:00'))),
            sec('pedestrian', [], at('市政府', 25.0411, 121.5650, $f('08:00')), at('', 25.0405, 121.5660, $f('08:02')), 120),
        ]]]]];
    }]);
    $res = maas_plan([25.0421, 121.5081], [25.0405, 121.5660], new DateTimeImmutable('2026-12-22T08:00:00+08:00'), true, 5, []);
    putenv('FAKE_NOW=2026-11-25T08:00:00+08:00');
    eq($res['journeys'], [], '沒有準時的就不放在主要推薦');
    eq(count($res['late']), 1);
    check(str_contains(implode('；', $res['warnings']), '沒有能在 08:00 前抵達的方案'), '明白說沒有適合的');
}

function test_plan_progress_steps()
{
    // 規劃中畫面：伺服器照實際做到哪一步寫進度（前端輪詢 plan_progress.php）
    require_once LIB_DIR . '/progress.php';
    reset_state();
    putenv('FAKE_NOW=2026-12-21T23:00:00+08:00');
    $tok = 'abcdef0123456789';
    plan_progress_start($tok);
    $seen = [];
    $inner = fake_depart_planner();
    fake_http(sample_tdx() + ['api/maas/routing' => function ($url) use ($inner, $tok, &$seen) {
        $seen[] = plan_progress_read($tok)['stage'] ?? null;  // 查 TDX 的當下，進度是「查詢」
        return $inner($url);
    }]);
    maas_plan([25.0145, 121.5343], [25.0478, 121.5170], new DateTimeImmutable('2026-12-22T08:00:00+08:00'), false, 5, []);
    putenv('FAKE_NOW=2026-11-25T08:00:00+08:00');
    $p = plan_progress_read($tok);
    eq(in_array($seen[0], ['query'], true), true, '第一次查 TDX 時是「查詢」');
    $keys = array_keys($p['steps']);
    eq(array_values(array_diff($keys, ['more'])), ['query', 'check', 'live', 'fare'], '步驟順序：查詢 →（找更多）→ 檢查轉乘 → 即時動態 → 票價：' . implode(',', $keys));
    eq($p['stage'], 'fare');
    eq(plan_progress_read('../../etc/passwd'), null, '代碼格式不對：不讀檔');
    plan_progress_end();
    eq(plan_progress_read($tok), null, '規劃結束就刪掉');
}

function test_rail_legs_get_train_number_and_type()
{
    // r12.1：臺鐵段要寫「自強 152 次」，不是「基隆-嘉義」；用今天的時刻表找出是哪一班
    reset_state();
    require_once LIB_DIR . '/rail.php';
    $p = fn($lon, $lat) => ['PositionLon' => $lon, 'PositionLat' => $lat];
    $st = fn($seq, $id, $name, $t) => ['StopSequence' => $seq, 'StationID' => $id, 'StationName' => ['Zh_tw' => $name], 'ArrivalTime' => $t, 'DepartureTime' => $t];
    fake_http([
        'v3/Rail/TRA/Station' => ['Stations' => [['StationID' => '1020', 'StationName' => ['Zh_tw' => '萬華'], 'StationPosition' => $p(121.499, 25.033)],
            ['StationID' => '4080', 'StationName' => ['Zh_tw' => '嘉義'], 'StationPosition' => $p(120.441, 23.479)]]],
        'v3/Rail/TRA/DailyTrainTimetable/Today' => ['TrainTimetables' => [
            ['TrainInfo' => ['TrainNo' => '152', 'TrainTypeName' => ['Zh_tw' => '自強(推拉式自強號且無自行車車廂)'], 'TripLine' => 1,
                'StartingStationName' => ['Zh_tw' => '基隆'], 'EndingStationName' => ['Zh_tw' => '嘉義']],
                'StopTimes' => [$st(1, '1020', '萬華', '05:50'), $st(2, '4080', '嘉義', '09:02')]],
            ['TrainInfo' => ['TrainNo' => '1102', 'TrainTypeName' => ['Zh_tw' => '區間車'], 'TripLine' => 0],  // 同一站、不同時間：不能配到
                'StopTimes' => [$st(1, '1020', '萬華', '06:05'), $st(2, '4080', '嘉義', '10:30')]]]],
        'v3/Rail/TRA/Shape' => ['Shapes' => []]]);
    $leg = fn($line, $a, $b) => ['mode' => 'tra', 'line' => $line, 'name' => $line, 'train_no' => null,
        'from' => ['name' => '萬華', 'time' => "2026-11-25T$a:00+08:00"], 'to' => ['name' => '嘉義', 'time' => "2026-11-25T$b:00+08:00"]];
    $js = [['legs' => [$leg('基隆-嘉義', '05:50', '09:02')]], ['legs' => [$leg('區間車', '06:05', '10:30')]], ['legs' => [$leg('不明', '07:00', '11:00')]]];
    maas_tag_rail_trains($js);
    $l = $js[0]['legs'][0];
    eq([$l['train_no'], $l['train_type'], $l['train_via'], $l['train_route']], ['152', '自強', '山線', '基隆－嘉義']);
    eq([$js[1]['legs'][0]['train_no'], $js[1]['legs'][0]['train_type']], ['1102', '區間']);
    eq($js[2]['legs'][0]['train_no'], null, '時間對不上的不猜');
    eq([rail_short_type('自強(3000)', 'tra'), rail_short_type('普悠瑪', 'tra'), rail_short_type('區間快', 'tra'), rail_short_type('', 'thsr')],
        ['新自強', '普悠瑪', '區間快', '高鐵']);
}

function test_bike_start_and_end_separately()
{
    // r12.1：YouBike 分成「起點騎」「終點騎」
    $now = new DateTimeImmutable('2026-11-25T08:00:00+08:00');
    reset_state();
    $p = maas_params([25.0, 121.5], [25.1, 121.6], null, false, 3, ['bike' => true, 'bike_start' => true, 'bike_end' => false], $now);
    eq([$p['first_mile_mode'], $p['last_mile_mode'], isset($p['first_mile_time']), isset($p['last_mile_time'])], ['3', '0', true, false], '只有起點騎');
    $p = maas_params([25.0, 121.5], [25.1, 121.6], null, false, 3, ['bike' => true, 'bike_start' => false, 'bike_end' => true], $now);
    eq([$p['first_mile_mode'], $p['last_mile_mode']], ['0', '3'], '只有終點騎');
    $p = maas_params([25.0, 121.5], [25.1, 121.6], null, false, 3, ['bike' => true], $now);
    eq([$p['first_mile_mode'], $p['last_mile_mode']], ['3', '3'], '舊的寫法：兩端都騎');
    $p = maas_params([25.0, 121.5], [25.1, 121.6], null, false, 3, ['bike' => false, 'bike_start' => true], $now);
    eq([$p['first_mile_mode'], $p['last_mile_mode']], ['0', '0'], '總開關關掉（比較走路的那次查詢）');
}

// ── r12.2：趕不上的班次、長途高鐵 ──────────────────────────────

const TPE_MAIN = [25.0478, 121.5170];
const TXG_HSR = [24.1120, 120.6158];

/**
 * 假的 TDX：起點騎 YouBike（first_mile_mode=3）時，第一班車在查詢時間後 1 分開，騎車那段排在查詢時間「之前」20 分
 * （實際看到的情況：16:05 查，回 15:59 出門）。走路時正常（走 4 分）。
 */
function fake_bike_backshift_planner(ArrayObject $asked): callable
{
    return function (string $url) use ($asked) {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $asked[] = $q;
        $t = new DateTimeImmutable($q['depart'] . '+08:00');
        $f = fn($x) => $x->format('Y-m-d\TH:i:s');
        $bike = ($q['first_mile_mode'] ?? '0') === '3';
        $routes = [];
        foreach ([0, 5, 10] as $k) {
            $ride = $t->modify('+' . (1 + $k) . ' minutes');
            $first = $bike
                ? sec('bicycle', [], at('', 25.0170, 121.5400, $f($ride->modify('-21 minutes'))), at('羅斯福路', 25.0146, 121.5341, $f($ride->modify('-1 minutes'))), 3000)
                : sec('pedestrian', [], at('', 25.0150, 121.5345, $f($ride->modify('-4 minutes'))), at('羅斯福路', 25.0146, 121.5341, $f($ride)), 250);
            $routes[] = ['sections' => [$first,
                sec('transit', ['mode' => 'Bus', 'name' => '648', 'shortName' => '648'],
                    at('羅斯福路', 25.0146, 121.5341, $f($ride)), at('台北車站', 25.0461, 121.5170, $f($ride->modify('+20 minutes')))),
            ]];
        }
        return ['data' => ['routes' => $routes]];
    };
}

function test_bike_start_departed_results_are_replaced_by_catchable_ones()
{
    // 起點騎 YouBike：TDX 回的方案出門時間都比現在早（15:59、16:06…）→ 不能排在最前面，要改查還趕得上的
    reset_state();
    putenv('FAKE_NOW=2026-12-22T16:05:00+08:00');
    $asked = new ArrayObject();
    fake_http(sample_tdx() + ['api/maas/routing' => fake_bike_backshift_planner($asked)]);
    $now = new DateTimeImmutable('2026-12-22T16:05:00+08:00');
    $res = maas_plan([25.0170, 121.5400], [25.0461, 121.5170], null, false, 5, ['bike' => true, 'bike_start' => true, 'bike_end' => false]);
    putenv('FAKE_NOW=2026-11-25T08:00:00+08:00');
    check(count($res['journeys']) >= 3, '還有 3 個以上可以選：' . count($res['journeys']));
    foreach ($res['journeys'] as $j) {
        check(maas_time($j['depart']) >= $now->modify('-1 minute'), "出門時間已過的不列（{$j['depart']}）");
    }
    $bikes = array_filter($res['journeys'], fn($j) => maas_has_mode([$j], 'bike'));
    check(count($bikes) >= 1, '往後挪再查後，騎 YouBike 的方案也有趕得上的');
    $bikeAsks = array_values(array_filter((array) $asked, fn($q) => $q['first_mile_mode'] === '3'));
    check(count($bikeAsks) >= 2 && $bikeAsks[1]['depart'] > '2026-12-22T16:25', '第一批都來不及：往後挪 20 分以上再查（' . ($bikeAsks[1]['depart'] ?? '-') . '）');
    $times = array_map(fn($q) => $q['depart'] . '/' . $q['first_mile_mode'], (array) $asked);
    eq(count($times), count(array_unique($times)), '不重複送同一個時間的查詢：' . implode(' ', $times));
    $arr = array_map(fn($j) => $j['arrive'], $res['journeys']);
    $sorted = $arr;
    sort($sorted);
    eq($arr, $sorted, '依抵達時間排');
}

function test_catch_up_time_only_when_everything_is_late()
{
    $now = new DateTimeImmutable('2026-12-22T16:05:00+08:00');
    $p = ['depart' => '2026-12-22T16:10:00'];
    $j = fn($d) => ['depart' => "2026-12-22T$d:00+08:00"];
    eq(maas_catch_up_time([$j('16:06')], $p, $now), null, '還趕得上：不用再查');
    $t = maas_catch_up_time([$j('15:59'), $j('16:01')], $p, $now);
    eq($t ? $t->format('H:i') : null, '16:22', '被往前推 11 分：從 16:10 再往後 11＋1 分');
    $t = maas_catch_up_time([$j('16:03')], ['depart' => '2026-12-22T16:06:00'], $now);
    eq($t ? $t->format('H:i') : null, '16:12', '往前推不到 5 分也至少跳 5 分');
}

/** 假的 TDX：台北 → 台中。可以搭臺鐵時只給臺鐵；不搭臺鐵時給高鐵 */
function fake_long_trip_planner(int $traMinutes, ArrayObject $asked): callable
{
    return function (string $url) use ($traMinutes, $asked) {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $asked[] = $q['transit'];
        $t = new DateTimeImmutable($q['depart'] . '+08:00');
        $f = fn($x) => $x->format('Y-m-d\TH:i:s');
        $tra = in_array('4', explode(',', $q['transit']), true);
        $o = TPE_MAIN;
        $d = TXG_HSR;
        $routes = [];
        foreach ($tra ? [1, 2, 3] : [15, 25, 35] as $k) {
            $ride = $t->modify("+$k minutes");
            $end = $ride->modify('+' . ($tra ? $traMinutes : 60) . ' minutes');
            $transport = $tra ? ['mode' => 'Rail', 'category' => 'TRA', 'name' => '花蓮-彰化', 'shortName' => '花蓮-彰化']
                : ['mode' => 'Rail', 'category' => 'THSR', 'name' => '高鐵', 'shortName' => '高鐵'];
            $routes[] = ['fare' => $tra ? 375 : 700, 'sections' => [
                sec('pedestrian', [], at('', $o[0] + 0.002, $o[1], $f($ride->modify('-5 minutes'))), at('台北', $o[0], $o[1], $f($ride)), 300),
                sec('transit', $transport, at('台北', $o[0], $o[1], $f($ride)), at('台中', $d[0], $d[1], $f($end))),
                sec('pedestrian', [], at('台中', $d[0], $d[1], $f($end)), at('', $d[0] + 0.002, $d[1], $f($end->modify('+4 minutes'))), 250),
            ]];
        }
        return ['data' => ['routes' => $routes]];
    };
}

function test_long_trip_also_asks_for_high_speed_rail()
{
    // 長途時 TDX 只給臺鐵：自動多查「不搭臺鐵」，高鐵比較快就排在最前面（不用自己把臺鐵關掉）
    reset_state();
    putenv('FAKE_NOW=2026-12-22T16:05:00+08:00');
    $asked = new ArrayObject();
    fake_http(sample_tdx() + ['api/maas/routing' => fake_long_trip_planner(170, $asked)]);
    $res = maas_plan([TPE_MAIN[0] + 0.002, TPE_MAIN[1]], [TXG_HSR[0] + 0.002, TXG_HSR[1]], null, false, 5, []);
    putenv('FAKE_NOW=2026-11-25T08:00:00+08:00');
    check(in_array('3,5,6,7,8,9', (array) $asked, true), '有一次是不搭臺鐵的查詢：' . implode(' | ', (array) $asked));
    check(maas_has_mode($res['journeys'], 'thsr'), '結果裡有高鐵');
    check(maas_has_mode($res['journeys'], 'tra'), '臺鐵也還在（比較便宜）');
    check(maas_has_mode([$res['journeys'][0]], 'thsr'), '高鐵比較快：排第一');
}

function test_long_trip_keeps_one_of_each_rail_kind()
{
    // 臺鐵比較快、方案數又只取 2 個：高鐵被擠出前兩名時，也補一個高鐵讓人自己比
    reset_state();
    putenv('FAKE_NOW=2026-12-22T16:05:00+08:00');
    $asked = new ArrayObject();
    fake_http(sample_tdx() + ['api/maas/routing' => fake_long_trip_planner(60, $asked)]);
    $res = maas_plan([TPE_MAIN[0] + 0.002, TPE_MAIN[1]], [TXG_HSR[0] + 0.002, TXG_HSR[1]], null, false, 2, []);
    putenv('FAKE_NOW=2026-11-25T08:00:00+08:00');
    $kinds = array_map(fn($j) => maas_has_mode([$j], 'thsr') ? 'thsr' : 'tra', $res['journeys']);
    eq($kinds, ['tra', 'tra', 'thsr'], '前兩名是臺鐵，再補一個高鐵');
}

function test_short_trip_does_not_ask_twice()
{
    // 市區（不到 40 公里）不多查高鐵，不多花 TDX 點數
    reset_state();
    putenv('FAKE_NOW=2026-12-22T16:05:00+08:00');
    $asked = new ArrayObject();
    fake_http(sample_tdx() + ['api/maas/routing' => function ($url) use ($asked) {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $asked[] = $q['transit'];
        return fake_depart_planner()($url);
    }]);
    maas_plan([25.0145, 121.5343], [25.0478, 121.5170], null, false, 3, []);
    putenv('FAKE_NOW=2026-11-25T08:00:00+08:00');
    check(!in_array('3,5,6,7,8,9', (array) $asked, true), '沒有不搭臺鐵的查詢');
}

function test_rail_tagging_tolerates_station_name_variants()
{
    // TDX 規劃寫「臺北(TRA)」、時刻表寫「臺北」：放寬比對，但只有一班符合才補車次
    reset_state();
    require_once LIB_DIR . '/rail.php';
    $p = fn($lon, $lat) => ['PositionLon' => $lon, 'PositionLat' => $lat];
    $st = fn($seq, $id, $name, $t) => ['StopSequence' => $seq, 'StationID' => $id, 'StationName' => ['Zh_tw' => $name], 'ArrivalTime' => $t, 'DepartureTime' => $t];
    fake_http([
        'v3/Rail/TRA/Station' => ['Stations' => [['StationID' => '1000', 'StationName' => ['Zh_tw' => '臺北'], 'StationPosition' => $p(121.517, 25.047)],
            ['StationID' => '3360', 'StationName' => ['Zh_tw' => '彰化'], 'StationPosition' => $p(120.538, 24.081)]]],
        'v3/Rail/TRA/DailyTrainTimetable/Today' => ['TrainTimetables' => [
            ['TrainInfo' => ['TrainNo' => '652', 'TrainTypeName' => ['Zh_tw' => '莒光'], 'TripLine' => 2,
                'StartingStationName' => ['Zh_tw' => '花蓮'], 'EndingStationName' => ['Zh_tw' => '彰化']],
                'StopTimes' => [$st(1, '1000', '臺北', '16:12'), $st(2, '3360', '彰化', '18:40')]]]],
        'v3/Rail/TRA/Shape' => ['Shapes' => []]]);
    $js = [['legs' => [['mode' => 'tra', 'line' => '花蓮-彰化', 'name' => '花蓮-彰化', 'train_no' => null,
        'from' => ['name' => '臺北(TRA)', 'time' => '2026-11-25T16:13:00+08:00'], 'to' => ['name' => '彰化車站', 'time' => '2026-11-25T18:41:00+08:00']]]]];
    maas_tag_rail_trains($js);
    eq([$js[0]['legs'][0]['train_no'], $js[0]['legs'][0]['train_type']], ['652', '莒光'], '站名寫法不同也找得到');
}
