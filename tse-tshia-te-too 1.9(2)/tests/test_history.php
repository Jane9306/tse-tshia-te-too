<?php
// 背景記錄與預測：公共自行車統計、容易沒車的站、北捷擁擠度
require_once LIB_DIR . '/transit.php';
require_once LIB_DIR . '/history.php';

function bike_fixture(int $rent): array
{
    $r = sample_tdx();
    $r['v2/Bike/Availability/City/Taipei'] = [['StationUID' => 'TPE500101001', 'AvailableRentBikes' => $rent, 'AvailableReturnBikes' => 28 - $rent, 'ServiceStatus' => 1]];
    return $r;
}

function test_bike_record_and_profile()
{
    reset_state();
    fake_http(bike_fixture(3));
    run_seed([]);
    $t = new DateTimeImmutable('2026-11-25T08:05:00+08:00');  // 星期三 08:00–08:30
    eq(record_bike('Taipei', $t), 1);
    foreach ([0, 0, 5] as $i => $rent) {  // 換一天、一樣的時段
        reset_state();
        fake_http(bike_fixture($rent));
        record_bike('Taipei', $t->modify('+' . ($i + 1) . ' days'));  // 四、五、六
    }
    $p = bike_profile('TPE500101001', $t);
    eq([$p['day_type'], $p['now_slot'], $p['now']['n'], $p['now']['avg'], $p['now']['empty']], ['平日', 16, 3, 1.0, 0.67], '平日三次：3、0、0 台；星期六不算');
    $wk = bike_profile('TPE500101001', $t->modify('+3 days'));
    eq([$wk['day_type'], $wk['now']['avg']], ['假日', 5.0]);
    $hot = bike_hotspots('Taipei', 2, 16);
    eq([count($hot), $hot[0]['empty'], $hot[0]['name']], [1, 0.67, '捷運公館站(2號出口)']);
    eq(db_query('SELECT COUNT(*) AS n FROM bike_history')[0]['n'], 4);
    history_cleanup($t->modify('+16 days'));
    eq((int) db_query('SELECT COUNT(*) AS n FROM bike_history')[0]['n'], 2, '14 天前的原始紀錄刪掉，統計留著');
    eq((int) db_query('SELECT SUM(samples) AS n FROM bike_stats')[0]['n'], 4);
}

function test_crowd_stats()
{
    reset_state();
    fake_http(sample_tdx());
    run_seed([]);
    $pdo = db();
    $t = new DateTimeImmutable('2026-11-25T08:05:00+08:00');
    foreach ([[2, 2, 3, 3, 2, 2], [3, 3, 4, 4, 3, 3]] as $i => $cars) {
        stats_add($pdo, 'crowd_stats', ['station_id' => 'BL12', 'cid' => '1', 'weekday' => 2, 'slot' => 16],
            ['samples' => 1, 'sum_level' => array_sum($cars) / 6], ['max_level' => max($cars)]);
    }
    eq(crowd_typical(['BL12', 'BL11'], $t), ['BL12|1' => 2.8]);
    eq((int) db_query('SELECT max_level FROM crowd_stats')[0]['max_level'], 4);
}
