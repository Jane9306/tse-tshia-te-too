<?php
// 臺鐵、高鐵列車位置推算（和 Python 版同樣的測資、同樣的答案）
require_once LIB_DIR . '/rail.php';

function stops3(): array
{
    return [['id' => 'A', 'name' => '甲', 'arr' => 600, 'dep' => 600], ['id' => 'B', 'name' => '乙', 'arr' => 610, 'dep' => 612],
        ['id' => 'C', 'name' => '丙', 'arr' => 630, 'dep' => 630]];
}

function test_estimate_schedule_only()
{
    $S = stops3();
    eq(rail_estimate($S, 590), null);
    eq(array_slice(rail_estimate($S, 599.5), 0, 4), [0, 0, 0.0, 'at']);
    $r = rail_estimate($S, 605);
    eq([$r[0], $r[1], round($r[2], 6), $r[3], $r[4]], [0, 1, 0.5, 'run', 'schedule']);
    eq(array_slice(rail_estimate($S, 611), 0, 4), [1, 1, 0.0, 'at']);
    eq(round(rail_estimate($S, 621)[2], 6), 0.5);
    eq(array_slice(rail_estimate($S, 630.5), 0, 4), [2, 2, 0.0, 'at']);
    eq(rail_estimate($S, 640), null);
}

function test_estimate_with_delay_and_live()
{
    $S = stops3();
    $r = rail_estimate($S, 615, 10);
    eq([$r[0], $r[1], round($r[2], 6)], [0, 1, 0.5], '誤點 10 分鐘');
    $r = rail_estimate($S, 640, 15, ['station' => 'B', 'status' => 2, 'delay' => 15]);
    eq([$r[0], $r[1], $r[4]], [1, 2, 'live']);
    eq(array_slice(rail_estimate($S, 700, 0, ['station' => 'B', 'status' => 1, 'delay' => 0]), 0, 4), [1, 1, 0.0, 'at']);
    $r = rail_estimate($S, 601, 0, ['station' => 'B', 'status' => 0, 'delay' => 0]);
    check($r[0] === 0 && $r[1] === 1 && $r[2] >= 0.85, '進站中');
    eq(rail_estimate($S, 631, 0, ['station' => 'C', 'status' => 2, 'delay' => 0]), null, '已到終點');
}

function tra_fixture(): array
{
    $p = fn($lon, $lat) => ['PositionLon' => $lon, 'PositionLat' => $lat];
    return [
        'v3/Rail/TRA/Station' => ['Stations' => [
            ['StationID' => '1000', 'StationName' => ['Zh_tw' => '臺北'], 'StationPosition' => $p(121.0, 25.0)],
            ['StationID' => '1010', 'StationName' => ['Zh_tw' => '萬華'], 'StationPosition' => $p(121.1, 25.1)],
            ['StationID' => '1020', 'StationName' => ['Zh_tw' => '板橋'], 'StationPosition' => $p(121.2, 25.1)]]],
        'v3/Rail/TRA/DailyTrainTimetable/Today' => ['TrainTimetables' => [
            ['TrainInfo' => ['TrainNo' => '152', 'TrainTypeName' => ['Zh_tw' => '自強(3000)'], 'StartingStationName' => ['Zh_tw' => '臺北'],
                'EndingStationName' => ['Zh_tw' => '板橋']], 'StopTimes' => [
                ['StopSequence' => 2, 'StationID' => '1010', 'StationName' => ['Zh_tw' => '萬華'], 'ArrivalTime' => '23:55', 'DepartureTime' => '23:56'],
                ['StopSequence' => 1, 'StationID' => '1000', 'StationName' => ['Zh_tw' => '臺北'], 'ArrivalTime' => '23:45', 'DepartureTime' => '23:45'],
                ['StopSequence' => 3, 'StationID' => '1020', 'StationName' => ['Zh_tw' => '板橋'], 'ArrivalTime' => '00:05', 'DepartureTime' => '00:05']]]]],
        'v3/Rail/TRA/TrainLiveBoard' => ['TrainLiveBoards' => [['TrainNo' => '152', 'StationID' => '1010', 'TrainStationStatus' => 2, 'DelayTime' => 3]]],
        'v3/Rail/TRA/Shape' => ['Shapes' => [['LineID' => 'WL', 'Geometry' => 'LINESTRING(121.0 25.0, 121.0 25.1, 121.1 25.1, 121.2 25.1)']]],
    ];
}

function test_tra_pipeline()
{
    fake_http(tra_fixture());
    $model = rail_model('tra');
    $stops = $model['trains'][0]['stops'];
    eq(array_column($stops, 'id'), ['1000', '1010', '1020']);
    eq($stops[2]['arr'], 1445.0, '00:05 跨日 → 24:05');
    $at = fn($h, $m) => new DateTimeImmutable(sprintf('2026-11-25T%02d:%02d:00+08:00', $h, $m));
    $f = rail_features('tra', $model, rail_live('tra'), $at(23, 59));
    $p = $f[0]['properties'];
    eq([$p['prev'], $p['next'], $p['delay'], $p['source'], $p['bearing']], ['萬華', '板橋', 3, 'live', 90]);
    check(is_int($p['speed']) && $p['speed'] >= 0, '時速');
    $c = rail_features('tra', $model, [], $at(23, 50))[0]['geometry']['coordinates'];
    check(abs($c[0] - 121.0) < 0.01 && abs($c[1] - 25.09) < 0.02, '沿 L 形鐵路在轉角附近：' . json_encode($c));
    // 存檔再讀回來還能用
    $again = rail_model('tra');
    eq(count($again['trains']), 1);
}

function test_train_run()
{
    fake_http(tra_fixture());
    $model = rail_model('tra');
    $r = rail_train_run('tra', $model['trains'][0], $model, rail_live('tra')['152'], 23 * 60 + 59);
    eq([$r['no'], $r['delay']], ['152', 3]);
    eq(array_column($r['stops'], 'name'), ['臺北', '萬華', '板橋']);
    eq(array_column($r['stops'], 'passed'), [true, true, false]);
    eq([$r['stops'][2]['arr'], $r['stops'][2]['est']], ['00:05', '00:08'], '誤點 3 分');
    check(count($r['passed']) >= 3 && count($r['ahead']) >= 2, '路線分兩段');
    eq($r['passed'][count($r['passed']) - 1], $r['ahead'][0], '兩段在列車的位置接起來');
}

function test_snapper_and_motion()
{
    $snap = new TrackSnapper([[[121.0, 25.0], [121.0, 25.1], [121.1, 25.1]]]);
    $a = [121.0, 25.0];
    $b = [121.1, 25.1];
    eq([$snap->heading($a, $b, 0.2), $snap->heading($a, $b, 0.8)], [0, 90], '先往北、轉彎後往東');
    check($snap->length($a, $b) > 20000, '沿線距離');
    $v = fn($t) => motion_speed($t, 3000, 180, 0.6);
    check($v(0) == 0 && $v(1) == 0 && $v(0.05) < $v(0.2) && abs($v(0.5) - $v(0.4)) < 1e-9 && $v(0.5) > 60 && $v(0.5) < 80, '速度曲線');
    $hs = motion_speed(0.5, 40000, 720, 0.5);
    check($hs > 220 && $hs < 300, "高鐵最高時速 $hs");
    eq(motion_speed(0.5, 0, 180, 0.6), null);
    eq(bearing([121.0, 25.0], [121.0, 25.0]), null);
}
