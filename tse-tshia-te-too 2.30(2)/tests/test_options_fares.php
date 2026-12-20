<?php
// 方案太少時多查幾班、YouBike 不算轉乘、捷運票價補上（同一趟站內轉乘只算一次）
require_once LIB_DIR . '/maas.php';
require_once LIB_DIR . '/fares.php';

/** 假的 TDX 旅運規劃：每次只給一個方案（像只搭捷運、頭尾騎 YouBike 時），捷運每 6 分一班 */
function fake_one_route_planner(): callable
{
    return function (string $url) {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $t = new DateTimeImmutable(($q['depart'] ?? '2026-11-25T08:00:00') . '+08:00');
        $atStation = $t->modify('+6 minutes');  // 騎 YouBike 5 分＋進站 1 分
        $first = new DateTimeImmutable('2026-11-25T08:04:00+08:00');
        $k = max(0, (int) ceil(($atStation->getTimestamp() - $first->getTimestamp()) / 360));
        $dep = $first->modify('+' . (6 * $k) . ' minutes');
        $f = fn(DateTimeImmutable $x) => $x->format('Y-m-d\TH:i:s');
        $pt = fn($name, $lat, $lon, $x) => ['time' => $f($x), 'place' => ['name' => $name, 'location' => ['lat' => $lat, 'lng' => $lon]]];
        $bikeEnd = $dep->modify('-1 minute');
        return ['data' => ['routes' => [['sections' => [
            ['type' => 'transit', 'transport' => ['mode' => 'Bike', 'name' => 'YouBike'], 'departure' => $pt('', 25.0300, 121.5600, $bikeEnd->modify('-5 minutes')),
                'arrival' => $pt('松山新城', 25.0350, 121.5650, $bikeEnd)],
            ['type' => 'transit', 'transport' => ['mode' => 'Subway', 'name' => '文湖線', 'shortName' => '文湖線', 'headsign' => '動物園'],
                'departure' => $pt('大安', 25.0330, 121.5435, $dep), 'arrival' => $pt('松山機場', 25.0630, 121.5520, $dep->modify('+12 minutes'))],
        ]]]]];
    };
}

function test_more_options_when_few()
{
    reset_state();
    $calls = fake_http(sample_tdx() + ['api/maas/routing' => fake_one_route_planner()]);
    $res = maas_plan([25.03, 121.56], [25.063, 121.552], new DateTimeImmutable('2026-11-25T08:00:00+08:00'), false, 5, ['bike' => true], 3);
    $deps = array_map(fn($j) => substr($j['legs'][1]['from']['time'], 11, 5), $res['journeys']);
    check(count($deps) >= 3, 'TDX 每次只給一個：多查幾次補到至少 3 個方案：' . implode('、', $deps));
    eq(array_slice($deps, 0, 3), ['08:16', '08:22', '08:28'], '是接下來的三班捷運（現在 08:00，TDX 至少從 5 分後查），不是同一班重複');
    $n = count(array_filter((array) $calls, fn($u) => str_contains($u, 'maas/routing')));
    check($n <= MAAS_QUERIES_FEW, "最多查 TDX " . MAAS_QUERIES_FEW . " 次（這次 $n 次）");
    eq($res['warnings'], [], 'YouBike 騎到捷運站不算轉乘：「轉乘至少 3 分」不會把方案全部濾掉');
}

function test_ride_key_and_slack()
{
    $leg = fn($mode, $line, $a, $b, $dur = 0) => ['mode' => $mode, 'line' => $line, 'duration' => $dur,
        'from' => ['time' => "2026-11-25T$a:00+08:00"], 'to' => ['time' => "2026-11-25T$b:00+08:00"]];
    $j1 = ['id' => 'a', 'legs' => [$leg('bike', 'YouBike', '08:00', '08:05', 300), $leg('metro', '文湖線', '08:06', '08:18')]];
    $j2 = ['id' => 'b', 'legs' => [$leg('bike', 'YouBike', '08:01', '08:05', 240), $leg('metro', '文湖線', '08:06', '08:18')]];
    eq(maas_ride_key($j1), maas_ride_key($j2), '晚一分鐘出門、搭同一班捷運：算同一個方案');
    eq(count(maas_merge([$j1], [$j2])), 1);
    eq(maas_transfer_slack($j1), null, '只有騎車＋一班捷運：沒有轉乘');
    $j3 = ['id' => 'c', 'legs' => [$leg('metro', '板南線', '08:00', '08:10'), $leg('bike', 'YouBike', '08:11', '08:16', 300), $leg('bus', '307', '08:18', '08:30')]];
    eq(maas_transfer_slack($j3), 3.0, '捷運 08:10 到、騎車 5 分、公車 08:18 開：留 3 分（騎車時間要扣掉）');
}

function test_metro_fares()
{
    reset_state();
    fake_http(sample_tdx() + ['v2/Rail/Metro/ODFare/TRTC' => [
        ['OriginStationID' => 'BL11', 'DestinationStationID' => 'BL12', 'Fares' => [['TicketType' => 1, 'FareClass' => 1, 'Price' => 20], ['TicketType' => 1, 'FareClass' => 4, 'Price' => 8]]],
        ['OriginStationID' => 'BL11', 'DestinationStationID' => 'R09', 'Fares' => [['TicketType' => 3, 'FareClass' => 1, 'Price' => 24], ['TicketType' => 1, 'FareClass' => 1, 'Price' => 25]]],
    ]]);
    run_seed([]);
    db()->exec("INSERT OR REPLACE INTO metro_station (station_id, operator_id, code, name_zh, search, light_rail, lat, lng) VALUES ('TRTC-R09', 'TRTC', 'R09', '台大醫院', '台大醫院', 0, 25.0417, 121.5163)");
    $pt = fn($name, $lat, $lon) => ['name' => $name, 'lat' => $lat, 'lon' => $lon, 'time' => null];
    $metro = fn($line, $code, $a, $b) => ['mode' => 'metro', 'line' => $line, 'fare' => null, 'metro' => ['operator' => 'TRTC', 'line' => $code], 'from' => $a, 'to' => $b];
    $js = [
        ['fare' => null, 'fare_partial' => false, 'legs' => [$metro('板南線', 'BL', $pt('西門', 25.04205, 121.50807), $pt('台北車站', 25.04612, 121.51703))]],
        ['fare' => 15, 'fare_partial' => true, 'legs' => [
            ['mode' => 'bus', 'line' => '307', 'fare' => 15, 'from' => $pt('公館', 25.0146, 121.5341), 'to' => $pt('西門', 25.0421, 121.5081)],
            $metro('板南線', 'BL', $pt('西門', 25.04205, 121.50807), $pt('台北車站', 25.04612, 121.51703)),
            ['mode' => 'station', 'fare' => null, 'from' => $pt('台北車站', 25.04612, 121.51703), 'to' => $pt('台北車站', 25.0463, 121.5167)],
            $metro('淡水信義線', 'R', $pt('台北車站', 25.04631, 121.51672), $pt('台大醫院', 25.0417, 121.5163))]],
    ];
    journeys_add_metro_fares($js);
    eq([$js[0]['fare'], $js[0]['fare_partial'], $js[0]['legs'][0]['fare']], [20, false, 20], '西門到台北車站 20 元（成人單程票）');
    eq([$js[1]['legs'][1]['fare'], $js[1]['legs'][3]['fare'], $js[1]['legs'][3]['fare_note']], [25, 0, '同一趟'], '板南線換淡水信義線沒出站：整趟西門→台大醫院 25 元，第二段不另收');
    eq([$js[1]['fare'], $js[1]['fare_partial']], [40, false], '公車 15＋捷運 25');
}
