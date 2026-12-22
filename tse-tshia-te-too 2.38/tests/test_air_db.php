<?php
// r12：航空資料庫——航空公司、機場、機型、定期航班班表（假的 TDX 回應，不花點數）
require_once LIB_DIR . '/air_db.php';
require_once LIB_DIR . '/linesearch.php';
require_once LIB_DIR . '/seed.php';

function air_fixture(): array
{
    $sched = function ($al, $no, $dep, $arr, $dt, $at, $days, $from = '2026-10-25', $to = '2027-03-28', $extra = []) {
        $f = ['AirlineID' => $al, 'FlightNumber' => $no, 'DepartureAirportID' => $dep, 'DepartureTime' => $dt, 'ArrivalAirportID' => $arr, 'ArrivalTime' => $at,
            'ScheduleStartDate' => $from, 'ScheduleEndDate' => $to];
        foreach (WEEKDAYS as $i => $d) {
            $f[$d] = $days[$i] === '1';
        }
        return $f + $extra;
    };
    return [
        'v2/Air/Airline' => [['AirlineID' => 'CI', 'AirlineICAO' => 'CAL', 'AirlineName' => ['Zh_tw' => '中華航空', 'En' => 'China Airlines'], 'AirlineNationality' => 'TW'],
            ['AirlineID' => 'B7', 'AirlineICAO' => 'UIA', 'AirlineName' => ['Zh_tw' => '立榮航空', 'En' => 'UNI Air']]],
        'v2/Air/Airport' => [['AirportID' => 'TSA', 'AirportName' => ['Zh_tw' => '臺北松山機場', 'En' => 'Taipei Songshan'], 'AirportPosition' => ['PositionLat' => 25.069, 'PositionLon' => 121.552]],
            ['AirportID' => 'MZG', 'AirportName' => ['Zh_tw' => '澎湖航空站'], 'AirportPosition' => ['PositionLat' => 23.568, 'PositionLon' => 119.628]],
            ['AirportID' => 'HND', 'AirportName' => ['Zh_tw' => '東京羽田機場', 'En' => 'Tokyo Haneda']]],
        'v2/Air/GeneralSchedule/Domestic' => [
            $sched('B7', '8601', 'TSA', 'MZG', '07:30', '08:20', '1111111'),
            $sched('B7', '8603', 'TSA', 'MZG', '09:10', '10:00', '1010100', '2026-10-25', '2027-03-28', ['AircraftType' => 'AT76']),
            $sched('B7', '8601', 'TSA', 'MZG', '07:50', '08:40', '1111111', '2026-06-01', '2026-10-24')],  // 已經結束的期間
        'v2/Air/GeneralSchedule/International' => [
            $sched('CI', 'CI220', 'TSA', 'HND', '08:20', '12:25', '1111111', '2026-10-25', '2027-03-28', ['CodeShare' => [['AirlineID' => 'JL', 'FlightNumber' => '5001']], 'AircraftType' => 'A333'])],
    ];
}

function seed_air(): void
{
    reset_state();
    fake_http(air_fixture());
    db_run_file(db(), seed_schema_path());
    step_air_reference();
    step_air_schedules();
}

function test_air_reference_tables()
{
    seed_air();
    $ci = air_airline('CI');
    eq([$ci['icao'], $ci['name_zh'], (int) $ci['taiwan']], ['CAL', '中華航空', 1]);
    eq(air_airline('CAL')['airline_id'], 'CI', '用 ICAO 三碼也找得到');
    eq(air_airline('KE')['name_zh'], '大韓航空', 'TDX 沒列的航空公司：程式裡的對照表補上');
    eq(air_airport_name('MZG'), '澎湖');
    eq(air_airport_name('HND'), '東京羽田');
    $t = air_aircraft_type('b77w');
    eq([$t['name'], $t['wake_name'], $t['body']], ['Boeing 777-300ER', '重型（H）', '廣體']);
    eq(air_aircraft_type('AT76')['body'], '螺旋槳');
    eq(air_aircraft_type('ZZZZ'), null);
}

function test_flight_number_parts()
{
    eq(flight_number_parts('CI100'), ['CI', '100']);
    eq(flight_number_parts('ci 0100'), ['CI', '100']);
    eq(flight_number_parts('CAL100'), ['CI', '100'], '呼號（ICAO）→ IATA 航班號');
    eq(flight_number_parts('B7 8601'), ['B7', '8601']);
    eq(flight_number_parts('ZZZ100'), null, '不認得的 ICAO 代碼');
    eq(flight_number_parts('板南線'), null);
}

function test_flight_schedules()
{
    seed_air();
    putenv('FAKE_NOW=2026-12-22T06:00:00+08:00');  // 週二
    $s = air_flight_schedules('B7', '8601');
    eq(count($s), 1, '已經結束的期間不列');
    eq([$s[0]['dep_name'], $s[0]['arr_name'], $s[0]['dep_time'], $s[0]['days_text'], $s[0]['today']], ['台北松山', '澎湖', '07:30', '每天', true]);
    $s3 = air_flight_schedules('B7', '8603')[0];
    eq([$s3['days_text'], $s3['today'], $s3['aircraft']], ['週一、三、五', false, 'ATR 72-600'], '週二沒飛；機型名稱');
    $ci = air_flight_schedules('CI', '220')[0];
    eq([$ci['flight'], $ci['codeshare'], $ci['aircraft']], ['CI220', ['JL5001'], 'Airbus A330-300'], '班號裡重複的航空公司代碼拿掉；共用班號');
    $jl = air_flight_schedules('JL', '5001');
    eq([count($jl), $jl[0]['flight'], $jl[0]['operated_by']], [1, 'CI220', '中華航空'], '查共用班號：找到實際執飛的班');
    eq(air_flight_schedules('CI', '22'), [], 'CI22 不會撈到 CI220');
    eq(air_route_by_callsign('CAL220')['arr'], 'HND', '呼號 → 今天的班表');
    $routes = air_airport_routes('TSA');
    eq(array_column($routes, 'arr'), ['HND', 'MZG'], '松山今天飛往：羽田、澎湖（班次一樣多照代碼）');
    eq($routes[1]['flights'], 1, '週二：8601 有飛、8603 沒飛');
    putenv('FAKE_NOW=2026-11-25T08:00:00+08:00');
}

function test_line_search_flight_schedule()
{
    seed_air();
    putenv('FAKE_NOW=2026-12-22T06:00:00+08:00');
    $r = line_search('B7 8601');
    putenv('FAKE_NOW=2026-11-25T08:00:00+08:00');
    eq([count($r['schedule']), $r['schedule'][0]['flight'], $r['schedule'][0]['arr_name']], [1, 'B78601', '澎湖'], '沒在飛的航班也查得到班表');
    eq(line_search('R10')['schedule'], [], '捷運站碼不會被當成航班');
}

function test_schedule_step_keeps_old_when_download_fails()
{
    seed_air();
    fake_http(['v2/Air/GeneralSchedule/Domestic' => ['__status' => 500, 'body' => 'down'], 'v2/Air/GeneralSchedule/International' => ['__status' => 500, 'body' => 'down']]);
    reset_state();
    $msg = step_air_schedules();
    check(str_contains($msg, '保留上次的'), $msg);
    eq((int) db_query('SELECT COUNT(*) AS n FROM air_schedule')[0]['n'], 4, '下載失敗：不清空班表');
}
