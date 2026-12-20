<?php
// 臺鐵、高鐵票價：用起訖站票價補上，加進整趟總車資
require_once LIB_DIR . '/fares.php';

function tra_odfare(): array
{
    $fare = fn($p) => [['TicketType' => 1, 'FareClass' => 1, 'CabinClass' => 1, 'Price' => $p], ['TicketType' => 1, 'FareClass' => 3, 'CabinClass' => 1, 'Price' => (int) ($p / 2)]];
    return ['ODFares' => [
        ['TrainType' => 6, 'Fares' => $fare(15)],   // 區間
        ['TrainType' => 3, 'Fares' => $fare(18)],   // 莒光
        ['TrainType' => 1, 'Fares' => $fare(23)],   // 自強
    ]];
}

function test_fare_pick()
{
    eq([fare_pick(tra_odfare(), 'tra', 0), fare_pick(tra_odfare(), 'tra', 1), fare_pick(tra_odfare(), 'tra', 2)], [15, 18, 23], '區間、莒光、自強');
    $thsr = [['Fares' => [['TicketType' => 1, 'FareClass' => 1, 'CabinClass' => 1, 'Price' => 1490], ['TicketType' => 1, 'FareClass' => 1, 'CabinClass' => 3, 'Price' => 1445],
        ['TicketType' => 1, 'FareClass' => 1, 'CabinClass' => 2, 'Price' => 2440]]]];
    eq(fare_pick($thsr, 'thsr'), 1490, '高鐵：成人、標準車廂對號座');
    eq([fare_train_rank('區間 1234'), fare_train_rank('莒光 511'), fare_train_rank('自強(普悠瑪) 152'), fare_train_rank('')], [0, 1, 2, 2]);
    eq(fare_pick([], 'tra'), null);
}

function test_rail_fares_added_to_total()
{
    reset_state();
    fake_http(sample_tdx() + ['v3/Rail/TRA/ODFare/1000/to/1010' => tra_odfare()]);
    run_seed([]);
    $from = ['name' => '台北', 'lat' => 25.0478, 'lon' => 121.5170, 'time' => null];
    $to = ['name' => '萬華車站', 'lat' => 25.0336, 'lon' => 121.4999, 'time' => null];
    $bus = ['mode' => 'bus', 'fare' => 15, 'from' => $from, 'to' => $from];
    $tra = ['mode' => 'tra', 'fare' => null, 'name' => '區間', 'line' => '1234', 'from' => $from, 'to' => $to];
    $js = [['fare' => 15, 'fare_partial' => true, 'legs' => [$bus, ['mode' => 'walk', 'fare' => null], $tra]],
        ['fare' => 30, 'fare_partial' => false, 'legs' => [$bus, $tra]],
        ['fare' => null, 'fare_partial' => false, 'legs' => [array_merge($tra, ['name' => '自強'])]]];
    journeys_add_rail_fares($js);
    eq([$js[0]['legs'][2]['fare'], $js[0]['fare'], $js[0]['fare_partial']], [15, 30, false], '公車 15 + 區間 15');
    eq($js[1]['fare'], 30, 'TDX 的總價已經包含鐵路段就不重複加');
    eq($js[2]['fare'], 23, '自強號');
}
