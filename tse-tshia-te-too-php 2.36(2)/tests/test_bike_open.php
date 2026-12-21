<?php
// r11：背景記錄的雙北 YouBike 改用市政府開放資料（不算 TDX 點數），抓不到自動改回 TDX
require_once LIB_DIR . '/transit.php';
require_once LIB_DIR . '/history.php';

/** 臺北市 v2 即時資料（新版欄位名稱） */
function taipei_open(array $rows): array
{
    return array_map(fn($r) => ['sno' => $r[0], 'sna' => 'YouBike2.0_' . $r[1], 'total' => 28, 'available_rent_bikes' => $r[2],
        'available_return_bikes' => 28 - $r[2], 'act' => $r[3] ?? '1', 'latitude' => 25.01475, 'longitude' => 121.5347, 'mday' => '2026-11-25 08:04:30'], $rows);
}

function tdx_bike_calls(ArrayObject $calls): int
{
    return count(array_filter((array) $calls, fn($u) => str_contains($u, 'Bike/Availability')));
}

function test_taipei_open_data_matches_tdx_station()
{
    reset_state();
    $r = sample_tdx();
    $r['youbike_immediate.json'] = taipei_open([['500101001', '捷運公館站(2號出口)', 7]]);
    $calls = fake_http($r);
    run_seed([]);
    $t = new DateTimeImmutable('2026-11-25T08:05:00+08:00');
    eq(record_bike('Taipei', $t), 1, '用站點代號對到 TDX 的 TPE500101001');
    eq($GLOBALS['BIKE_LAST_SOURCE']['Taipei'], 'open');
    eq(tdx_bike_calls($calls), 0, '沒有向 TDX 要即時車數（不扣點）');
    $row = db_query('SELECT station_id, rent, return_slots FROM bike_history')[0];
    eq([$row['station_id'], (int) $row['rent'], (int) $row['return_slots']], ['TPE500101001', 7, 21], '和原本 TDX 的紀錄同一個站號，歷史接得起來');
}

function test_match_by_name_when_code_differs()
{
    reset_state();
    $r = sample_tdx();
    $r['youbike_immediate.json'] = taipei_open([['999999999', '捷運公館站(2號出口)', 4]]);
    fake_http($r);
    run_seed([]);
    eq(record_bike('Taipei', new DateTimeImmutable('2026-11-25T08:15:00+08:00')), 1, '代號對不到就比站名');
}

function test_paused_station_not_recorded()
{
    reset_state();
    $r = sample_tdx();
    $r['youbike_immediate.json'] = taipei_open([['500101001', '捷運公館站(2號出口)', 0, '0']]);
    $r['v2/Bike/Availability/City/Taipei'] = [['StationUID' => 'TPE500101001', 'AvailableRentBikes' => 0, 'AvailableReturnBikes' => 28, 'ServiceStatus' => 2]];
    fake_http($r);
    run_seed([]);
    record_bike('Taipei', new DateTimeImmutable('2026-11-25T08:25:00+08:00'));
    eq($GLOBALS['BIKE_LAST_SOURCE']['Taipei'], 'tdx', '唯一的一站暫停營運：開放資料對到的站不到一半，這次改用 TDX');
}

function test_falls_back_to_tdx_when_open_data_fails()
{
    reset_state();
    $r = sample_tdx();
    $r['youbike_immediate.json'] = ['__status' => 500, 'body' => 'oops'];
    $r['v2/Bike/Availability/City/Taipei'] = [['StationUID' => 'TPE500101001', 'AvailableRentBikes' => 5, 'AvailableReturnBikes' => 23, 'ServiceStatus' => 1]];
    $calls = fake_http($r);
    run_seed([]);
    eq(record_bike('Taipei', new DateTimeImmutable('2026-11-25T08:35:00+08:00')), 1, '開放資料壞了，照樣記得到');
    eq($GLOBALS['BIKE_LAST_SOURCE']['Taipei'], 'tdx');
    eq(tdx_bike_calls($calls), 1, '這一次才向 TDX 要');
}

function test_new_taipei_pages_and_old_field_names()
{
    reset_state();
    $page = function (int $from, int $n) {
        $rows = [];
        for ($i = 0; $i < $n; $i++) {  // 新北的欄位：sbi_quantity、bemp、tot_quantity、lat、lng
            $rows[] = ['sno' => (string) (500201000 + $from + $i), 'sna' => 'YouBike2.0_新北站' . ($from + $i), 'sbi_quantity' => (string) ($i % 9),
                'bemp' => '5', 'tot_quantity' => '14', 'act' => '1', 'lat' => '25.01', 'lng' => '121.46'];
        }
        return $rows;
    };
    $r = sample_tdx();
    $r['/json?page=0&size=1000'] = $page(0, 1000);
    $r['/json?page=1&size=1000'] = $page(1000, 30);
    $calls = fake_http($r);
    run_seed([]);
    $n = record_bike('NewTaipei', new DateTimeImmutable('2026-11-25T08:45:00+08:00'));
    eq($n, 1030, '翻兩頁：1,030 站（TDX 站點清單拿不到時，用 NWT＋站點代號）');
    eq($GLOBALS['BIKE_LAST_SOURCE']['NewTaipei'], 'open');
    eq(db_query("SELECT COUNT(*) AS n FROM bike_history WHERE station_id = 'NWT500201005'")[0]['n'], 1);
    eq(tdx_bike_calls($calls), 0);
}
